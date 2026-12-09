<?php
/**
 * Хранит базовую цену для измерения движения датастрима («палки»).
 * update($ts, $value) возвращает базу. Размер движения равен $value - $base.
 *
 * $ts и $dt задаются в секундах. Порог паузы равен 1.5 * $dt.
 * Начальная база равна $initValue. Пока с последнего update() прошло
 * меньше порога, база сохраняется. При паузе >= порога базой становится
 * последняя цена ПЕРЕД паузой. Затем update() запоминает новую цену.
 *
 * Пример при $initValue = 100 и $dt = 0.001 (1 ms). Порог паузы 1.5 ms.
 * Для удобства время в таблице указано в миллисекундах.
 *
 *   ts   цена   база   дельта   Почему update() вернул эту базу
 *    1    100    100       0    Первое событие, база равна initValue.
 *   10    101    100      +1    Пауза 9 ms. Последняя цена до паузы — 100.
 *   20    101    101       0    Пауза 10 ms. Базой стала цена 101 из ts10.
 *   21    102    101      +1    С ts20 прошла 1 ms. База осталась 101.
 *   30    103    102      +1    Пауза 9 ms. Базой стала цена 102 из ts21.
 *   30    104    102      +2    Вторая цена в той же ms. База всё ещё 102.
 *   31    103    102      +1    Откат через 1 ms. Палка та же, дельта сжалась.
 *   40    105    103      +2    Пауза 9 ms. Базой стала цена 103 из ts31.
 *
 * Каждый update() обновляет время последнего события, даже если цена
 * повторилась, как в ts20. При непрерывном потоке база может сохраняться
 * сколько угодно долго. Например, при $dt = 0.010 для смены базы нужна
 * пауза >= 15 ms. На всей ленте выше база тогда осталась бы равной 100.
 *
 * get($ts) тоже учитывает прошедшую паузу и возвращает актуальную базу.
 * Точкой отсчёта остаётся последний update(), поэтому частые чтения
 * не продлевают палку. Время вызовов update() и get() должно не убывать.
 */
class MA_PrevBase implements MA_Interface {

    // $ts и $dt в секундах. Сетка времени с точностью до 1 us.
    public function __construct($initValue, $dt) {
        if ($dt <= 0) {
            throw new InvalidArgumentException('dt must be positive');
        }

        $this->_base = $initValue;
        $this->_value = $initValue;
        $this->_gapThreshold = $dt * 1.5;
    }

    private function _advance($ts) {
        # debug:start
        if ($ts < $this->_lastTs) {
            throw new LogicException("MA time travel $ts < {$this->_lastTs}");
        }
        $this->_lastTs = $ts;
        # debug:end

        if ($ts - $this->_lastUpdateTs >= $this->_gapThreshold) {
            $this->_base = $this->_value;
        }
    }

    public function update($ts, $value) {
        $this->_advance($ts);
        $this->_lastUpdateTs = $ts;
        $this->_value = $value;
        return $this->_base;
    }

    public function get($ts) {
        $this->_advance($ts);
        return $this->_base;
    }

    private $_base;
    private $_value;
    private $_gapThreshold;
    private $_lastUpdateTs = 0.0;
    private $_lastTs = 0.0;

}