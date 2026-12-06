<?php
/**
 * Eventic Packages
 * Copyright (C) 2007-2025 WebProduction
 *
 * @author Maxim Miroshnichenko <max@miroshnichenko.org>
 */

/**
 * UDPConnected на отправку быстрее на 16% - я проверял это на hot-cold benchmark
 */
class Connection_SocketUDPConnected extends Connection_SocketUDP {

    // @todo override read() to socket_recv()

    public function __construct($host, $port, $localPort = false) {
        parent::__construct();

        // @todo verify host & port
        $this->_host = $host;
        $this->_port = $port;
        $this->_localPort = $localPort;
    }

    public function connect() {
        if ($this->_localPort) {
            if (!socket_bind($this->_socket, '0.0.0.0', $this->_localPort)) {
                throw new Connection_Exception(__CLASS__." cannot bind to local port {$this->_localPort}");
            }
        }
        if (!socket_connect($this->_socket, $this->_host, $this->_port)) {
            throw new Connection_Exception(__CLASS__." cannot UDP connect to $this->_host:$this->_port");
        }
    }

    public function write($message, $messageSize) {
        if (socket_write(
            $this->_socket,
            $message,
            $messageSize,
        ) != $messageSize) {
            # debug:start
            Cli::Print_n(__CLASS__.": {$this->_host}:{$this->_port} write error: ".socket_strerror(socket_last_error($this->_socket)));
            # debug:end

            // reconnect
            $this->connect();

            // повторная отправка
            socket_write(
                $this->_socket,
                $message,
                $messageSize,
            ) == $messageSize;
        }
    }

    private $_host; // string
    private $_port; // int
    private $_localPort; // int

}