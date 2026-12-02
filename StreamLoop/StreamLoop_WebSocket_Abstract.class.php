<?php
/**
 * Важное отличие StreamLoop_WebSocket от Connection_WebSocket:
 * SL_WS вызывает selectTimeout только ради websocket-layer frame-ping-pong, он не вызывает его
 * ради пустых callback.
 * Если нужны пустые callback - то надо добавлять timer внутрь StreamLoop.
 * Такой подход делает меньше вызовов selectTimeout и позволяет держать сильно больше WebSocket-handler-ов внутри одного StreamLoop,
 * но timer не будет синхронизирован с last event от websocket. Хотя он и в C_WS может быть не синхронизирован из-за app-layer & iframe-layer ping-pong.
 */
abstract class StreamLoop_WebSocket_Abstract extends StreamLoop_TCP_Abstract {

    abstract protected function _onReceive($tsReceived, $payload, $opcode);

    protected function _updateUpgradeParams($path, $headerArray = [], $writeArray = []) {
        $this->_path = $path;
        $this->_writeArray = $writeArray;
        $this->_headerArray = $headerArray;
    }

    public function connect() {
        // перед connect я вызываю _beforeConnect() чтобы он задал параметры соединения если надо
        $this->_beforeConnect();

        $this->_buffer = '';

        $this->_createAndConnectTCP();

        // state меняем после createAndConnectTCP, потому он может кинуть exception и всему пизда, а state будет connecting
        $this->_state = StreamLoop_TCP_Const::STATE_CONNECTING;

        // на каждый connect новый период пинга:
        // плавно от 10.00 до 15.00 sec
        $this->_pingPeriod = rand(1000, 1500) * 0.01;
    }

    public function disconnect() {
        // дисконнект закрывает снимает регистрацию handler'a и закрывает stream.
        // это приводит к тому, что SL временно забывает про handler и не ебет его
        $this->_loop->unregisterHandler($this); // on disconnect

        $this->streamID = 0;
        $this->stream = null; // вместо fclose

        $this->_buffer = '';
        $this->_fragmentOpcode = -1;
        $this->_fragmentPayload = '';

        $this->_state = StreamLoop_TCP_Const::STATE_DISCONNECTED;
    }

    public function readyRead($tsSelect) {
        // if-tree optimization
        if ($this->_state == StreamLoop_TCP_Const::STATE_READY) {
            // buffer to locals
            $buffer = $this->_buffer;

            // stream to locals, это оправдано для resource, потому что чаще всего 2 вызова;
            // но есть нюанс: если в процессе чтения вызовется eof > throwError > disconnect, то disconnect поставит stream=null,
            // но у меня он еще останется в этом цикле. Теоретически это не приведет к проблемам, максимум fread(null) и это будет Error/Exception,
            // но такое редко может быть.
            // Все равно stream to locals сильно оправдан для drain.
            $stream = $this->stream;

            /*
             * Обяснение по меткам времени:
             * - за счет того, что я делаю fread drain, то на втором круге fread уже могут быть новые данные.
             * - из-за этого точное время tsReceived просто негде замерять: если до fread - то может быть опережение, после fread - опоздание.
             * - поэтому я ориентируюсь на tsSelect, это время сразу после epoll/socket_select, которое показываетч то сейчас надо делать fread по этому сокету.
             * = в некоторых случаях оно будет опережать данные, но это несколько us (даже не ms), но чаще всего оно будет более близкое к реальному hw ts.
             */

            /**
             * Текущие параметры @performance
             * fread от 0.8 до 5 us, разброс, в среднем 2 us
             * парсинг одного ws frame - 300 ns
             * а внутри уже разбор json/prce и это долго, может быть 1-2 us на все
             * = поэтому мы стараемся сократить количество fread и сократить количество onreceive, чтобы меньше парсить
             */

            // один общий try-catch экономит до 11% cpu time если вызовов onReceive несколько
            try {
                // === STEP 1: drain fread to byffer ===
                // из-за особенностей TLS надо делать drain:
                // потому что если доступно две записи, то хоть 100 мегабайт в fread укажи - он вернет только первую.
                // в live это редкий случай, но бывает.
                // читаю до 5 раз по 64К

                // для no-crypto не нужен drain, но я не могу занести это в переменную drainLimit, потому что будет постоянный to locals ее.
                // выгоднее внутри проверять if length < 64K - на выход
                for ($drainCounter = 1; $drainCounter <= 5; $drainCounter++) {
                    $data = fread($stream, 65536); // 64K

                    # debug:start
                    Cli::Print_n(__CLASS__ . ": drain=$drainCounter fread(".strlen($data).") $data");
                    # debug:end

                    if ($data) {
                        // так надо делать для if-tree hot path: потому что данные чаще есть чем нет
                        $buffer .= $data;

                        // если у меня нет шифрования и fread вернул меньше запрашиваемого - то stop drain, дальше данных нет
                        // тут чаще no-crypto, поэтому оно первое в if-tree
                        if ($this->_cryptoInverted) {
                            // 11 ns на вызов strlen + 4 на if = это быстрее чем один fread на втором круге
                            if (strlen($data) < 65536) {
                                break;
                            }
                        }
                    } elseif ($data === '') {
                        // EOF я проверяю только если считали путосту и только на первом круге drain-чтения
                        if ($drainCounter == 1) {
                            $this->_checkEOF($tsSelect);
                            return; // новых байтов нет, старый хвост уже лежит в $this->_buffer
                        }
                        break;
                    } elseif ($data === false) {
                        // в редких случаях ошибка fread:
                        // в неблокирующем режиме если данных нет - то будет string ''
                        // а если false - то это ошибка чтения
                        // например, PHP Warning: fread(): SSL: Connection reset by peer
                        //$errorString = error_get_last()['message'];
                        //break; // сначала разберем то, что успели прочитать

                        // насрать: если соединение закрылось, то проще сразу сказать что всему пиздец чем дочитывать данные
                        throw new StreamLoop_Exception(StreamLoop_TCP_Const::ERROR_CLOSED);
                    } else {
                        // здесь $data === '0', длина заведомо равна 1
                        $buffer .= $data;

                        if ($this->_cryptoInverted) {
                            break;
                        }
                    }
                }

                // === STEP 2: ws frame parser ===
                $bufLen = strlen($buffer); // O(1)
                $offset = 0;

                // минимальный заголовок - 2 байта
                while ($bufLen - $offset >= 2) {
                    $secondByte = ord($buffer[$offset + 1]);

                    // === FAST PATH ===
                    // законченный TEXT-кадр, без маски, длина через 126
                    if ($secondByte == 126) { // Маски нет, длина payload записана следующими двумя байтами
                        if ($buffer[$offset] == "\x81") { // FIN=1, RSV=0, opcode=text
                            // Для заголовка нужны 4 байта.
                            if ($bufLen - $offset < 4) {
                                break;
                            }

                            $payloadLength = (ord($buffer[$offset + 2]) << 8) | ord($buffer[$offset + 3]);

                            $frameEnd = $offset + 4 + $payloadLength;

                            // кадр еще не дочитан
                            if ($frameEnd > $bufLen) {
                                break;
                            }

                            if ($frameEnd === $bufLen) {
                                $this->_onReceive($tsSelect, substr($buffer, $offset + 4, $payloadLength), 1);
                            } elseif ($this->_lastFrameOnlyInverted) {
                                $this->_onReceive($tsSelect, substr($buffer, $offset + 4, $payloadLength), 1);
                            }

                            $this->_active = true;

                            // Сразу переходим к следующему кадру.
                            $offset = $frameEnd;
                            continue;
                        }
                    }

                    // === NORMAL PATH ===
                    $lenFlag = $secondByte & 0x7F;

                    if ($lenFlag == 126) { // чаще всего срабатывает 126
                        $maskOffset = 4; // 2 + 2 bytes ext len
                        if ($bufLen - $offset < $maskOffset) {
                            break;
                        }
                        $payloadLength = (ord($buffer[$offset + 2]) << 8) | ord($buffer[$offset + 3]);
                    } elseif ($lenFlag == 127) { // 127 почти никогда не срабатывает
                        $maskOffset = 10; // 2 + 8 bytes ext len
                        if ($bufLen - $offset < $maskOffset) {
                            break;
                        }
                        // я проверял, тут unpack(J) это правильно и это быстрее чем ord
                        $payloadLength = unpack('J', $buffer, $offset + 2)[1];
                    } else {
                        $maskOffset = 2;
                        $payloadLength = $lenFlag; // 0..125
                    }

                    // разные ветки на if masked or not, причем обычно NOT masked:
                    if ($secondByte < 128) {
                        // not masked
                        $frameLength = $maskOffset + $payloadLength;
                        if ($bufLen - $offset < $frameLength) {
                            break;
                        }

                        $payload = substr(
                            $buffer,
                            $offset + $maskOffset,
                            $payloadLength
                        );
                    } else {
                        // masked
                        $frameLength = $maskOffset + $payloadLength + 4;
                        if ($bufLen - $offset < $frameLength) {
                            break;
                        }

                        $payload = substr(
                            $buffer,
                            $offset + $maskOffset + 4,
                            $payloadLength
                        );

                        $maskKey = substr($buffer, $offset + $maskOffset, 4);

                        // повторяем маску до длины payload и XOR'им строкой
                        //$mask = str_repeat($maskKey, ($payloadLength + 3) >> 2);
                        //$payload ^= substr($mask, 0, $payloadLength);
                        // XOR возьмет только strlen($payload) байт из правого операнда автоматически
                        $payload ^= str_repeat($maskKey, ($payloadLength >> 2) + 1);
                    }

                    // обработка опкодов
                    $firstByte = ord($buffer[$offset]);
                    $fin = ($firstByte & 0x80) !== 0;
                    $opcode = $firstByte & 0x0F;

                    if ($opcode == 0x1) { // text
                        # debug:start
                        Cli::Print_n(__CLASS__.': received opcode='.$opcode.' '.$payload);
                        # debug:end

                        if ($fin) {
                            //var_dump(($offset + $frameLength) === $bufLen);
                            $this->_onReceive($tsSelect, $payload, $opcode); // text
                        } else {
                            $this->_fragmentOpcode = $opcode;
                            $this->_fragmentPayload = $payload;
                        }
                    } elseif ($opcode == 0x2) { // binary
                        # debug:start
                        Cli::Print_n(__CLASS__.': received opcode='.$opcode.' '.$payload);
                        # debug:end

                        if ($fin) {
                            //var_dump(($offset + $frameLength) === $bufLen);
                            $this->_onReceive($tsSelect, $payload, $opcode); // binary
                        } else {
                            $this->_fragmentOpcode = $opcode;
                            $this->_fragmentPayload = $payload;
                        }
                    } elseif ($opcode == 0x0) { // continuation
                        # debug:start
                        Cli::Print_n(__CLASS__.': received opcode='.$opcode.' '.$payload);
                        # debug:end

                        if ($this->_fragmentOpcode < 0) {
                            throw new StreamLoop_Exception(StreamLoop_WebSocket_Const::ERROR_UNKNOWN_OPCODE);
                        }

                        $this->_fragmentPayload .= $payload;

                        if ($fin) {
                            $this->_onReceive($tsSelect, $this->_fragmentPayload, $this->_fragmentOpcode); // fragmented
                            $this->_fragmentOpcode = -1;
                            $this->_fragmentPayload = '';
                        }
                    } elseif ($opcode == 0xA) { // FRAME PONG
                        # debug:start
                        Cli::Print_n(__CLASS__ . ": received frame-pong $payload");
                        # debug:end
                    } elseif ($opcode == 0x9) { // FRAME PING
                        # debug:start
                        Cli::Print_n(__CLASS__ . ": received frame-ping & sent frame-pong $payload");
                        # debug:end

                        $this->write($payload, 0xA); // pong
                    } elseif ($opcode == 0x8) { // FRAME CLOSED
                        throw new StreamLoop_Exception(StreamLoop_TCP_Const::ERROR_CLOSED);
                    } else {
                        throw new StreamLoop_Exception(StreamLoop_WebSocket_Const::ERROR_UNKNOWN_OPCODE);
                    }

                    // спец-костыль: если данные идут - похер на iframe ping-pong
                    $this->_active = true;

                    // Сдвигаем указатель на следующий фрейм
                    $offset += $frameLength;
                }

                if ($offset == $bufLen) {
                    // если прочитали все - буфер очищаем
                    $this->_buffer = '';
                } else {
                    // иначе смещаем его на остаток
                    $this->_buffer = substr($buffer, $offset);
                }
            } catch (StreamLoop_Exception $se) {
                $this->throwError($tsSelect, $se->getMessage());
            } catch (Exception $ue) {
                // тут вылетаем, но надо сделать disconnect
                $this->throwError($tsSelect, StreamLoop_TCP_Const::ERROR_USER, $ue->getMessage());
            } catch (Throwable $te) {
                // более жесткая ошибка
                $this->throwError($tsSelect, StreamLoop_TCP_Const::ERROR_USER, $te->getMessage());
            }

            return;
        } elseif ($this->_state == StreamLoop_TCP_Const::STATE_HANDSHAKING) {
            $this->_processHandshake($tsSelect);
        } elseif ($this->_state == StreamLoop_WebSocket_Const::STATE_UPGRADING) {
            $this->_checkUpgrade($tsSelect);
        }
    }

    public function readyWrite($tsSelect) {
        switch ($this->_state) {
            case StreamLoop_TCP_Const::STATE_CONNECTING:
                if ($this->_crypto) {
                    // коннект установился, я готов к записи
                    $host = $this->getDestinationHost(); // to locals: 2+
                    stream_context_set_option($this->stream, [
                        'ssl' => [
                            'SNI_enabled' => true,
                            'SNI_server_name' => $host,
                            'verify_peer' => false,
                            'verify_peer_name' => false,
                            'peer_name' => $host, // так надо делать если я перебираю IPшники хоста
                            'allow_self_signed' => true,
                        ],
                    ]);

                    $this->_state = StreamLoop_TCP_Const::STATE_HANDSHAKING;

                    // NB! НЕ ставим write, потому что во время handshaking всегда идет write и просто зайобка CPU, я проверял
                    $this->_loop->updateHandlerFlagsR($this); // connecting done -> handshaking

                    $this->_processHandshake($tsSelect);
                } else {
                    // Обычный ws:// — TLS-handshake не нужен
                    $this->_startUpgrade($tsSelect);
                }
                return;
            case StreamLoop_TCP_Const::STATE_HANDSHAKING:
                $this->_processHandshake($tsSelect);
                return;
            case StreamLoop_WebSocket_Const::STATE_UPGRADING:
                $this->_checkUpgrade($tsSelect);
                return;
        }
    }

    public function readyTimeout($tsSelect) {
        /*
         * idle ping logic: @todo какая-то мутная логика ping-pong
         * - изначально после подключения ставится первый интервал в 10-15 sec (rand) updateHandlerTimeout(),
         *   а флаг active = 1 (bool)
         * - при каждом pong ставится active =1 и продлевается updateHandlerTimeout() на 10-15 sec rand
         * - когда запускается readyTimeout():
         *   если флаг active = 1, то я ставлю active = 0 и вбрасываю ping и продлеваю updateHandlerTimeout на 10-15 sec rand.
         *   если флаг active = 0 - я выхожу по ошибке что мол нет iframe pong'a
         *
         * Таким образом интервалы длинные, нет бесконечных проверок в конце каждого read.
         * плюс я отказываюсь от переменных ping intrval чтобы их не запрашивать все время.
         */

        if ($this->_state == StreamLoop_TCP_Const::STATE_READY) {
            // в состоянии READY может прилететь timeout только ради ping
            if ($this->_active) {
                $this->_active = false;
                $this->write('', 9); // ping

                # debug:start
                Cli::Print_n(__CLASS__.": sent frame-ping");
                # debug:end
            } else {
                $this->throwError($tsSelect, StreamLoop_WebSocket_Const::ERROR_NO_PONG);
                return;
            }

            $this->_loop->updateStreamTimeout($this->streamID, $tsSelect + $this->_pingPeriod); // readyTimeout => next ping
        } else {
            // во всех остальных случаях я нарвался на проблему что за timeout я не смог установить соединение и сделать handshake/upgrade
            // (то есть не успел аж до ready)
            $this->throwError($tsSelect, StreamLoop_TCP_Const::ERROR_TIMEOUT);
        }
    }

    private function _checkUpgrade($tsSelect) {
        // @todo тут построчный fgets, нужен drain если я хочу быстрый upgrade
        $line = fgets($this->stream, 4096);

        if ($line) {
            $this->_buffer .= $line; // to locals не нужен, меньше 4х использований
            // пустая строка - конец блока заголовков
            if ($line == "\r\n" || $line == "\n") {
                if (explode(' ', $this->_buffer, 3)[1] == '101') {
                    // вот тут опционально ебашим writeArray если он передан, за один fwrite syscall
                    // @todo write можно вызвать в onReady и тогда его не передавать в SL_WS вообще
                    if ($this->_writeArray) {
                        $this->writeMulti($this->_writeArray);
                    }

                    $this->_state = StreamLoop_TCP_Const::STATE_READY;

                    // таймер двигаем вперед на 10-15 сек
                    $this->_loop->updateStreamTimeout($this->streamID, $tsSelect + $this->_pingPeriod); // upgrading done -> ready with iframe-layer ping-pong

                    $this->_buffer = '';

                    // считаем соединение активно и с ни все ок
                    $this->_active = true;

                    $this->_onReady($tsSelect);
                } else {
                    # debug:start
                    Cli::Print_n(__CLASS__.': invalid upgrade response: '.$this->_buffer);
                    # debug:end

                    $this->throwError($tsSelect, StreamLoop_WebSocket_Const::ERROR_UPGRADE);
                    return;
                }
            }
        } elseif ($line === false) {
            $this->_checkEOF($tsSelect); // in upgrade
        }
    }

    private function _processHandshake($tsSelect) {
        if ($this->_checkEOF($tsSelect)) { // in handshake
            return; // на выход потому что ошибка уже выкинута
        }

        $return = stream_socket_enable_crypto(
            $this->stream,
            true,
            STREAM_CRYPTO_METHOD_TLS_CLIENT
        );

        // тут нужны ===, потому что если вернется int 0 - то надо пробовать еще раз
        if ($return === true) {
            $this->_startUpgrade($tsSelect);
        } elseif ($return === false) {
            $this->throwError($tsSelect, StreamLoop_TCP_Const::ERROR_HANDSHAKE);
        }
    }

    private function _startUpgrade($tsSelect) {
        fwrite(
            $this->stream,
            "GET {$this->_path} HTTP/1.1\r\nHost: ".$this->getDestinationHost()."\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\nSec-WebSocket-Version: 13\r\n"
            . ($this->_headerArray ? implode("\r\n", $this->_headerArray)."\r\n" : '')
            . "\r\n"
        );

        $this->_state = StreamLoop_WebSocket_Const::STATE_UPGRADING;
        $this->_loop->updateHandlerFlagsR($this); // handshaking done -> upgrading

        $this->_checkUpgrade($tsSelect);
    }

    public function write($data, $opcode = 1) {
        try {
            // @todo не хватает проверки на результат записи
            fwrite(
                $this->stream,
                $this->_encodeMessage($data, $opcode)
            );
        } catch (Throwable $te) {
            $this->throwError(
                microtime(true),
                StreamLoop_TCP_Const::ERROR_CLOSED,
                $te->getMessage()
            );
        }
    }

    public function writeMulti($dataArray, $opcode = 1) {
        // важно: метод не проверяет массив на пустоту, это надо контроллировать снаружи

        $s = '';
        foreach ($dataArray as $data) {
            $s .= $this->_encodeMessage($data, $opcode);
        }

        try {
            // @todo не хватает проверки на результат записи
            fwrite(
                $this->stream,
                $s
            );
        } catch (Throwable $te) {
            $this->throwError(
                microtime(true),
                StreamLoop_TCP_Const::ERROR_CLOSED,
                $te->getMessage()
            );
        }
    }

    private function _encodeMessage($data, $opcode = 1) {
        $length = strlen($data);

        // @todo можно кешировать chr opcode

        if ($length <= 125) {
            return chr(0x80 | $opcode) . chr(0x80 | $length)."\x00\x00\x00\x00".$data;
        } elseif ($length <= 0xFFFF) {
            return chr(0x80 | $opcode) . $this->_chr126 . chr($length >> 8) . chr($length)."\x00\x00\x00\x00".$data;
        } else {
            // 64-bit length (network order)
            return chr(0x80 | $opcode). $this->_chr127 . pack('J', $length)."\x00\x00\x00\x00".$data;
        }
    }

    public function setLastFrameOnlyMode($mode) {
        $this->_lastFrameOnlyInverted = !$mode;
    }

    public function __construct(StreamLoop $loop) {
        parent::__construct($loop);

        $this->_chr126 = chr(0x80 | 126);
        $this->_chr127 = chr(0x80 | 127);
    }

    private $_writeArray = [];
    /**
     * @var array<string>
     */
    private $_headerArray = [];
    private $_path = ''; // string
    private $_buffer = ''; // string
    private $_active = false; // bool, см логику idle ping @todo rf naming
    private $_chr126, $_chr127;
    private $_pingPeriod = 0.0; // float
    private $_fragmentOpcode = -1; // -1 это null, я так сделал чтобы не делать === потому что оно тяжелее чем ==
    private $_fragmentPayload = '';
    private $_lastFrameOnlyInverted = true; // default false, but inverted

}