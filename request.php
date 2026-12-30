<?php

/**
 * Plugin BatchEdit: User request
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Mykola Ostrovskyy <dwpforge@gmail.com>
 */

use dokuwiki\File\Resolver;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
require_once(DOKU_PLUGIN . 'batchedit/engine.php');

/**
 * As of DW 2023-04-04 the \dokuwiki\File\Resolver class is abstact with only
 * two concrete implementations (PageResolver, MediaResolver). This child class
 * is used to access basic namespace resolution from the abstract base.
 */
class BatcheditNamespaceResolver extends Resolver
{
}

class BatcheditRequest
{
    public const COMMAND_WELCOME = 'welcome';
    public const COMMAND_PREVIEW = 'preview';
    public const COMMAND_APPLY = 'apply';

    private $command;
    private $sessionId;
    private $namespace;
    private $regexp;
    private $replacement;
    private $summary;
    private $minorEdit;
    private $appliedMatches;

    /**
     *
     */
    public function __construct($config)
    {
        global $INPUT;

        $this->command = $this->parseCommand();

        if ($this->command == self::COMMAND_WELCOME) {
            return;
        }

        $config->update($this->parseOptions());

        $this->sessionId = $this->parseSessionId();
        $this->namespace = $this->parseNamespace();
        $this->regexp = $this->parseRegexp($config);
        $this->replacement = $this->parseReplacement();
        $this->summary = $this->parseSummary();
        $this->minorEdit = $INPUT->post->has('minor');

        if ($this->command == self::COMMAND_APPLY || $config->getConf('keepmarks')) {
            $this->appliedMatches = $this->parseAppliedMatches();
        }
    }

    /**
     *
     */
    public function getCommand()
    {
        return $this->command;
    }

    /**
     *
     */
    public function getSessionId()
    {
        return $this->sessionId;
    }

    /**
     *
     */
    public function getNamespace()
    {
        return $this->namespace;
    }

    /**
     *
     */
    public function getRegexp()
    {
        return $this->regexp;
    }

    /**
     *
     */
    public function getReplacement()
    {
        return $this->replacement;
    }

    /**
     *
     */
    public function getSummary()
    {
        return $this->summary;
    }

    /**
     *
     */
    public function getMinorEdit()
    {
        return $this->minorEdit;
    }

    /**
     *
     */
    public function getAppliedMatches()
    {
        return $this->appliedMatches;
    }

    /**
     *
     */
    private function parseCommand()
    {
        global $INPUT;

        if ($INPUT->server->str('REQUEST_METHOD') !== 'POST' || !$INPUT->post->has('cmd')) {
            return self::COMMAND_WELCOME;
        }

        $cmd = $INPUT->post->arr('cmd');
        if ($cmd === []) {
            throw new BatcheditException('err_invreq');
        }

        $command = key($cmd);

        if (($command != 'preview') && ($command != 'apply')) {
            throw new BatcheditException('err_invreq');
        }

        return $command;
    }

    /**
     *
     */
    private function parseOptions()
    {
        global $INPUT;

        if (!$INPUT->post->has('searchmode')) {
            throw new BatcheditException('err_invreq');
        }

        $options = [];

        $options['searchmode'] = $INPUT->post->str('searchmode');
        $options['matchcase'] = $INPUT->post->has('matchcase');
        $options['multiline'] = $INPUT->post->has('multiline');
        $options['advregexp'] = $INPUT->post->has('advregexp');
        $options['matchctx'] = $INPUT->post->has('matchctx');
        $options['ctxchars'] = $INPUT->post->str('ctxchars');
        $options['ctxlines'] = $INPUT->post->str('ctxlines');
        $options['searchlimit'] = $INPUT->post->has('searchlimit');
        $options['searchmax'] = $INPUT->post->str('searchmax');
        $options['keepmarks'] = $INPUT->post->has('keepmarks');
        $options['markpolicy'] = $INPUT->post->str('markpolicy');
        $options['tplpatterns'] = $INPUT->post->has('tplpatterns');
        $options['checksummary'] = $INPUT->post->has('checksummary');

        return $options;
    }

    /**
     *
     */
    private function parseSessionId()
    {
        global $INPUT;

        $session = $INPUT->post->str('session');
        if (!BatcheditSessionCache::isValidSessionId($session)) {
            return '';
        }

        return $session;
    }

    /**
     *
     */
    private function parseNamespace()
    {
        global $INPUT;

        if (!$INPUT->post->has('namespace')) {
            throw new BatcheditException('err_invreq');
        }

        $namespace = trim($INPUT->post->str('namespace'));

        if ($namespace != '') {
            global $ID;
            $resolver = new BatcheditNamespaceResolver($ID);
            $resolved = [];

            foreach (explode(',', $namespace) as $ns) {
                $ns = trim($ns) . ':';

                if ($ns[0] == '-') {
                    $resolved[] = '-' . $resolver->resolveId(substr($ns, 1));
                } else {
                    $resolved[] = $resolver->resolveId($ns);
                }
            }

            $namespace = implode(',', $resolved);
        }

        return $namespace;
    }

    /**
     *
     */
    private function parseRegexp($config)
    {
        global $INPUT;

        if (!$INPUT->post->has('search')) {
            throw new BatcheditException('err_invreq');
        }

        $regexp = trim($INPUT->post->str('search'));

        if ($regexp == '') {
            throw new BatcheditException('err_nosearch');
        }

        if ($config->getConf('searchmode') == 'regexp') {
            if ($config->getConf('advregexp')) {
                if (preg_match('/^([^\w\\\\]|_).+?\1[imsxADSUXJu]*$/s', $regexp) != 1) {
                    throw new BatcheditException('err_invregexp');
                }
            } else {
                $regexp = "\033" . str_replace("\033", '\\' . "\033", $regexp) . "\033um";
            }
        } else {
            $regexp = "\033" . preg_quote($regexp, "\033") . "\033";
        }

        $regexp = str_replace("\r\n", "\n", $regexp);

        if (!$config->getConf('matchcase')) {
            $regexp .= 'i';
        }

        return $regexp;
    }

    /**
     *
     */
    private function parseReplacement()
    {
        global $INPUT;

        if (!$INPUT->post->has('replace')) {
            throw new BatcheditException('err_invreq');
        }

        $replace = str_replace("\r\n", "\n", $INPUT->post->str('replace'));

        $unescape = function ($matches) {
            static $unescaped = ['n' => "\n", 'r' => "\r", 't' => "\t"];

            if (strlen($matches[1]) % 2) {
                return substr($matches[1], 1) . $unescaped[$matches[2]];
            }
            return $matches[0];
        };

        return preg_replace_callback('/(\\\\+)([nrt])/', $unescape, $replace);
    }

    /**
     *
     */
    private function parseSummary()
    {
        global $INPUT;

        if (!$INPUT->post->has('summary')) {
            throw new BatcheditException('err_invreq');
        }

        return $INPUT->post->str('summary');
    }

    /**
     *
     */
    private function parseAppliedMatches()
    {
        global $INPUT;

        if (!$INPUT->post->has('apply')) {
            return [];
        }

        $matchIds = json_decode($INPUT->post->str('apply'));

        if (!is_array($matchIds)) {
            throw new BatcheditException('err_invreq');
        }

        return $matchIds;
    }
}
