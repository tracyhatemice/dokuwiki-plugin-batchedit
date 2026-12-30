<?php

/**
 * Plugin BatchEdit
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Mykola Ostrovskyy <dwpforge@gmail.com>
 */

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Ip;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
require_once(DOKU_PLUGIN . 'batchedit/admin.php');
require_once(DOKU_PLUGIN . 'batchedit/config.php');
require_once(DOKU_PLUGIN . 'batchedit/server.php');

class action_plugin_batchedit extends ActionPlugin
{
    public const YEAR_IN_SECONDS = 31536000;

    /**
     * Register callbacks
     */
    public function register(EventHandler $controller)
    {
        if ($this->isBatchEditAjax()) {
            $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'onAjaxCallUnknown');
        }

        if (!$this->isBatchEdit()) {
            return;
        }

        $controller->register_hook('ACTION_HEADERS_SEND', 'BEFORE', $this, 'onBeforeHeadersSend');
        $controller->register_hook('TPL_METAHEADER_OUTPUT', 'BEFORE', $this, 'onBeforeMetaheaderOutput');
    }

    /**
     *
     */
    public function onAjaxCallUnknown($event, $param)
    {
        if ($event->data == 'batchedit') {
            $event->preventDefault();
            $event->stopPropagation();

            $server = new BatcheditServer($this);

            $server->handle();
        }
    }

    /**
     *
     */
    public function onBeforeHeadersSend($event, $param)
    {
        global $conf;

        if (!auth_isadmin()) {
            return;
        }

        $admin = admin_plugin_batchedit::getInstance();

        if ($admin == null) {
            return;
        }

        $cookieDir = empty($conf['cookiedir']) ? DOKU_REL : $conf['cookiedir'];
        setcookie(
            BatcheditConfig::COOKIE,
            $admin->getConfig()->serialize(),
            [
                'expires' => time() + self::YEAR_IN_SECONDS,
                'path' => $cookieDir,
                'secure' => !empty($conf['securecookie']) && Ip::isSsl(),
                'samesite' => 'Strict',
            ]
        );
    }

    /**
     *
     */
    public function onBeforeMetaheaderOutput($event, $param)
    {
        if (!auth_isadmin()) {
            return;
        }

        $this->addTemplateHeaderInclude($event, 'interface.css');
        $this->addTemplateHeaderInclude($event, 'server.js');
        $this->addTemplateHeaderInclude($event, 'interface.js');
        $this->addTemplateHeaderInclude($event, 'js.cookie.js');
    }

    /**
     *
     */
    private function isBatchEditAjax()
    {
        global $INPUT;

        return $INPUT->str('call') === 'batchedit';
    }

    /**
     *
     */
    private function isBatchEdit()
    {
        global $INPUT;

        return $INPUT->str('do') === 'admin' && $INPUT->str('page') === 'batchedit';
    }

    /**
     *
     */
    private function addTemplateHeaderInclude($event, $fileName)
    {
        $type = '';
        $fileName = DOKU_BASE . 'lib/plugins/batchedit/' . $fileName;

        switch (pathinfo($fileName, PATHINFO_EXTENSION)) {
            case 'css':
                $type = 'link';
                $data = ['type' => 'text/css', 'rel' => 'stylesheet', 'href' => $fileName];
                break;

            case 'js':
                $type = 'script';
                $data = [
                    'type' => 'text/javascript',
                    'charset' => 'utf-8',
                    'src' => $fileName,
                    '_data' => '',
                    'defer' => 'defer',
                ];
                break;
        }

        if ($type != '') {
            $event->data[$type][] = $data;
        }
    }
}
