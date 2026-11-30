<?php
/**
 * экспоненциальный счётчик: каждый вызов сразу добавляет +N, а между вызовами накопленное значение затухает
 */
class MA_ExponentialCount implements MA_Interface {

    public function __construct($tau) {
        if ($tau <= 0) {
            throw new InvalidArgumentException('tau must be positive');
        }

        $this->_tauInverted = 1 / $tau;
    }

    private function _advance($ts) {
        if ($this->_ts > 0) {
            // внимание! тут специально считается отрицательное dt, чтобы потом в exp не пихать минус
            $dt = $this->_ts - $ts;

            // тут может быть time walk, потому что я вызываю ее по tsEvent которые путаются,
            // это не проблема
            if ($dt < 0) {
                $this->_count *= exp($dt * $this->_tauInverted);
            }
        }

        $this->_ts = $ts;
    }

    public function update($ts, $value = 1.0) {
        $this->_advance($ts);
        $this->_count += $value;
        return $this->_count;
    }

    public function get($ts) {
        $this->_advance($ts);
        return $this->_count;
    }

    private $_tauInverted; // float
    private $_ts = 0.0;
    private $_count = 0.0;
}