<?php

/**
 * Plugin BatchEdit: Configuration
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Mykola Ostrovskyy <dwpforge@gmail.com>
 */

class BatcheditConfig
{
    public const COOKIE = 'BatchEditConfig';

    private $config;

    private static $defaults = [
        'searchmode' => 'text',
        'matchcase' => false,
        'multiline' => false,
        'advregexp' => false,
        'matchctx' => true,
        'ctxchars' => 50,
        'ctxlines' => 3,
        'searchlimit' => true,
        'searchmax' => 100,
        'keepmarks' => false,
        'markpolicy' => 1,
        'tplpatterns' => false,
        'checksummary' => true
    ];

    /**
     *
     */
    public function __construct()
    {
        $this->config = [];

        $this->loadCookie();
    }

    /**
     *
     */
    public function update($options)
    {
        $this->load($options);
    }

    /**
     *
     */
    public function getConfig()
    {
        return array_merge(self::$defaults, $this->config);
    }

    /**
     *
     */
    public function getConf($id)
    {
        if (array_key_exists($id, $this->config)) {
            return $this->config[$id];
        }

        if (array_key_exists($id, self::$defaults)) {
            return self::$defaults[$id];
        }

        return '';
    }

    /**
     *
     */
    public function serialize()
    {
        return json_encode($this->config);
    }

    /**
     *
     */
    private function loadCookie()
    {
        if (!array_key_exists(self::COOKIE, $_COOKIE)) {
            return;
        }

        $cookie = json_decode($_COOKIE[self::COOKIE], true);

        if (!is_array($cookie)) {
            return;
        }

        $this->load($cookie);
    }

    /**
     * Sanitize user-provided data
     */
    private function load($options)
    {
        if (array_key_exists('searchmode', $options)) {
            $this->config['searchmode'] = $options['searchmode'] == 'regexp' ? 'regexp' : 'text';
        }

        $this->loadBoolean($options, 'matchcase');
        $this->loadBoolean($options, 'multiline');
        $this->loadBoolean($options, 'advregexp');
        $this->loadBoolean($options, 'matchctx');
        $this->loadInteger($options, 'ctxchars', 500);
        $this->loadInteger($options, 'ctxlines', 50);

        if ($this->getConf('ctxchars') == 0) {
            $this->config['matchctx'] = false;
        }

        $this->loadBoolean($options, 'searchlimit');
        $this->loadInteger($options, 'searchmax', 10000);

        if ($this->getConf('searchmax') == 0) {
            $this->config['searchlimit'] = false;
        }

        $this->loadBoolean($options, 'keepmarks');
        $this->loadInteger($options, 'markpolicy', 4);
        $this->loadBoolean($options, 'tplpatterns');
        $this->loadBoolean($options, 'checksummary');
        $this->loadInteger($options, 'searchheight', 2000);
        $this->loadInteger($options, 'replaceheight', 2000);
    }

    /**
     *
     */
    private function loadBoolean($options, $id)
    {
        if (array_key_exists($id, $options)) {
            $this->config[$id] = $options[$id] == true;
        }
    }

    /**
     *
     */
    private function loadInteger($options, $id, $max = null)
    {
        if (array_key_exists($id, $options) && $options[$id] !== '') {
            $val = max(intval($options[$id]), 0);
            if ($max !== null) {
                $val = min($val, $max);
            }
            $this->config[$id] = $val;
        }
    }
}
