<?php
class MA_JumpBase implements MA_Interface {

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

        if ($ts - $this->_lastChangeTs >= $this->_gapThreshold) {
            $this->_base = $this->_value;
        }
    }

    public function update($ts, $value) {
        $this->_advance($ts);

        if ($value != $this->_value) {
            $this->_lastChangeTs = $ts;
            $this->_value = $value;
        }

        return $this->_value - $this->_base;
    }

    public function get($ts) {
        $this->_advance($ts);
        return $this->_value - $this->_base;
    }

    private $_base;
    private $_value;
    private $_gapThreshold;
    private $_lastChangeTs = 0.0;
    private $_lastTs = 0.0;

}