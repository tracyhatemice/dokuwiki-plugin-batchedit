<?php

/**
 * Plugin BatchEdit: Search and replace engine
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Mykola Ostrovskyy <dwpforge@gmail.com>
 */

use dokuwiki\Utf8\Clean;
use dokuwiki\Utf8\PhpString;
use dokuwiki\Search\Indexer;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
require_once(DOKU_PLUGIN . 'batchedit/interface.php');

class BatcheditException extends Exception
{
    private $arguments;

    /**
     * Accepts message id followed by optional arguments.
     */
    public function __construct($messageId)
    {
        parent::__construct($messageId);

        $this->arguments = func_get_args();
    }

    /**
     *
     */
    public function getArguments()
    {
        return $this->arguments;
    }
}

class BatcheditEmptyNamespaceException extends BatcheditException
{
    /**
     *
     */
    public function __construct($namespace)
    {
        parent::__construct('err_emptyns', $namespace);
    }
}

class BatcheditPageApplyException extends BatcheditException
{
    /**
     * Accepts message and page ids followed by optional arguments.
     */
    public function __construct($messageId, $pageId)
    {
        parent::__construct(...func_get_args());
    }
}

class BatcheditAccessControlException extends BatcheditPageApplyException
{
    /**
     *
     */
    public function __construct($pageId)
    {
        parent::__construct('war_norights', $pageId);
    }
}

class BatcheditPageLockedException extends BatcheditPageApplyException
{
    /**
     *
     */
    public function __construct($pageId, $lockedBy)
    {
        parent::__construct('war_pagelock', $pageId, $lockedBy);
    }
}

class BatcheditMatchApplyException extends BatcheditPageApplyException
{
    /**
     *
     */
    public function __construct($matchId)
    {
        parent::__construct('war_matchfail', $matchId);
    }
}

class BatcheditMatch
{
    private $pageOffset;
    private $originalText;
    private $replacedText;
    private $contextBefore;
    private $contextAfter;
    private $marked;
    private $applied;

    /**
     *
     */
    public function __construct($pageText, $pageOffset, $text, $regexp, $replacement, $contextChars, $contextLines)
    {
        $this->pageOffset = $pageOffset;
        $this->originalText = $text;
        $replaced = @preg_replace($regexp, $replacement, $text);
        if ($replaced === null) {
            throw new BatcheditException('err_pregfailed');
        }
        $this->replacedText = $replaced;
        $this->contextBefore = $this->cropContextBefore($pageText, $pageOffset, $contextChars, $contextLines);
        $this->contextAfter = $this->cropContextAfter(
            $pageText,
            $pageOffset + strlen($text),
            $contextChars,
            $contextLines
        );
        $this->marked = false;
        $this->applied = false;
    }

    /**
     *
     */
    public function getPageOffset()
    {
        return $this->pageOffset;
    }

    /**
     *
     */
    public function getOriginalText()
    {
        return $this->originalText;
    }

    /**
     *
     */
    public function getReplacedText()
    {
        return $this->replacedText;
    }

    /**
     *
     */
    public function getContextBefore()
    {
        return $this->contextBefore;
    }

    /**
     *
     */
    public function getContextAfter()
    {
        return $this->contextAfter;
    }

    /**
     *
     */
    public function mark($marked = true)
    {
        $this->marked = $marked;
    }

    /**
     *
     */
    public function isMarked()
    {
        return $this->marked;
    }

    /**
     *
     */
    public function apply($pageText, $offsetDelta)
    {
        $pageOffset = $this->pageOffset + $offsetDelta;
        $currentText = substr($pageText, $pageOffset, strlen($this->originalText));

        if ($currentText !== $this->originalText) {
            throw new BatcheditMatchApplyException('#' . $this->pageOffset);
        }

        $before = substr($pageText, 0, $pageOffset);
        $after = substr($pageText, $pageOffset + strlen($this->originalText));

        $this->applied = true;

        return $before . $this->replacedText . $after;
    }

    /**
     *
     */
    public function rollback()
    {
        $this->applied = false;
    }

    /**
     *
     */
    public function isApplied()
    {
        return $this->applied;
    }

    /**
     *
     */
    public function __serialize(): array
    {
        return [$this->pageOffset, $this->originalText, $this->replacedText,
                $this->contextBefore, $this->contextAfter, $this->marked, $this->applied];
    }

    /**
     *
     */
    public function __unserialize(array $data): void
    {
        [
            $this->pageOffset,
            $this->originalText,
            $this->replacedText,
            $this->contextBefore,
            $this->contextAfter,
            $this->marked,
            $this->applied,
        ] = $data;
    }

    /**
     *
     */
    private function cropContextBefore($pageText, $pageOffset, $contextChars, $contextLines)
    {
        if ($contextChars == 0) {
            return '';
        }

        $start = Clean::correctIdx($pageText, max(0, $pageOffset - $contextChars * 4), true);
        $slice = substr($pageText, $start, $pageOffset - $start);

        $context = PhpString::substr($slice, -$contextChars);
        $count = preg_match_all('/\n/', $context, $match, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        if ($count > $contextLines) {
            return substr($context, $match[$count - $contextLines - 1][0][1] + 1);
        }

        return $context;
    }

    /**
     *
     */
    private function cropContextAfter($pageText, $pageOffset, $contextChars, $contextLines)
    {
        if ($contextChars == 0) {
            return '';
        }

        $end = Clean::correctIdx($pageText, min(strlen($pageText), $pageOffset + $contextChars * 4), false);
        $slice = substr($pageText, $pageOffset, $end - $pageOffset);
        $context = PhpString::substr($slice, 0, $contextChars);
        $count = preg_match_all('/\n/', $context, $match, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        if ($count > $contextLines) {
            return substr($context, 0, $match[$contextLines][0][1]);
        }

        return $context;
    }
}

class BatcheditPage
{
    private $id;
    private $matches;

    /**
     *
     */
    public function __construct($id)
    {
        $this->id = $id;
        $this->matches = [];
    }

    /**
     *
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     *
     */
    public function findMatches($regexp, $replacement, $limit, $contextChars, $contextLines, $applyTemplatePatterns)
    {
        $text = rawWiki($this->id);
        $count = @preg_match_all($regexp, $text, $match, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        if ($count === false) {
            throw new BatcheditException('err_pregfailed');
        }

        $interrupted = false;

        if ($limit >= 0 && $count > $limit) {
            $count = $limit;
            $interrupted = true;
        }

        if ($applyTemplatePatterns) {
            $data = [
                'id' => $this->id,
                'tpl' => $replacement,
                'tplfile' => '',
                'doreplace' => true
            ];

            $replacement = parsePageTemplate($data);
        }

        for ($i = 0; $i < $count; $i++) {
            $this->addMatch(
                $text,
                $match[$i][0][1],
                $match[$i][0][0],
                $regexp,
                $replacement,
                $contextChars,
                $contextLines
            );
        }

        return $interrupted;
    }

    /**
     *
     */
    public function getMatches()
    {
        return $this->matches;
    }

    /**
     *
     */
    public function markMatch($offset)
    {
        if (array_key_exists($offset, $this->matches)) {
            $this->matches[$offset]->mark();
        }
    }

    /**
     *
     */
    public function hasMarkedMatches()
    {
        $result = false;

        foreach ($this->matches as $match) {
            if ($match->isMarked()) {
                $result = true;
                break;
            }
        }

        return $result;
    }

    /**
     *
     */
    public function hasUnmarkedMatches()
    {
        $result = false;

        foreach ($this->matches as $match) {
            if (!$match->isMarked()) {
                $result = true;
                break;
            }
        }

        return $result;
    }

    /**
     *
     */
    public function hasUnappliedMatches()
    {
        $result = false;

        foreach ($this->matches as $match) {
            if (!$match->isApplied()) {
                $result = true;
                break;
            }
        }

        return $result;
    }

    /**
     *
     */
    public function applyMatches($summary, $minorEdit)
    {
        $locked = false;
        try {
            $this->lock();
            $locked = true;

            $text = rawWiki($this->id);
            $originalLength = strlen($text);
            $count = 0;

            foreach ($this->matches as $match) {
                if ($match->isMarked()) {
                    $text = $match->apply($text, strlen($text) - $originalLength);
                    $count++;
                }
            }

            saveWikiText($this->id, $text, $summary, $minorEdit);
        } catch (Exception $error) {
            $this->rollbackMatches();

            if ($error instanceof BatcheditMatchApplyException) {
                $error = new BatcheditMatchApplyException($this->id . $error->getArguments()[1]);
            }

            throw $error;
        } finally {
            if ($locked) {
                unlock($this->id);
            }
        }

        return $count;
    }

    /**
     *
     */
    public function __serialize(): array
    {
        return [$this->id, $this->matches];
    }

    /**
     *
     */
    public function __unserialize(array $data): void
    {
        [$this->id, $this->matches] = $data;
    }

    /**
     *
     */
    private function addMatch($text, $offset, $matched, $regexp, $replacement, $contextChars, $contextLines)
    {
        $this->matches[$offset] = new BatcheditMatch(
            $text,
            $offset,
            $matched,
            $regexp,
            $replacement,
            $contextChars,
            $contextLines
        );
    }

    /**
     *
     */
    private function lock()
    {
        if (auth_quickaclcheck($this->id) < AUTH_EDIT) {
            throw new BatcheditAccessControlException($this->id);
        }

        $lockedBy = checklock($this->id);

        if ($lockedBy != false) {
            throw new BatcheditPageLockedException($this->id, $lockedBy);
        }

        lock($this->id);
    }

    /**
     *
     */
    private function rollbackMatches()
    {
        foreach ($this->matches as $match) {
            $match->rollback();
        }
    }
}

class BatcheditSessionCache
{
    public const PRUNE_PERIOD = 3600;

    private $expirationTime;

    private const ALLOWED_CLASSES = [
        BatcheditPage::class,
        BatcheditMatch::class,
        BatcheditErrorMessage::class,
        BatcheditWarningMessage::class,
    ];

    /**
     *
     */
    public static function isValidSessionId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $id) === 1;
    }

    /**
     *
     */
    private static function getCacheDir(): string
    {
        global $conf;

        return $conf['cachedir'] . '/batchedit';
    }

    /**
     *
     */
    public static function getFileName($name, $ext = '')
    {
        if (!is_string($name) || !self::isValidSessionId($name)) {
            throw new BatcheditException('err_invreq');
        }
        if ($ext !== '' && (!is_string($ext) || preg_match('/^[a-z0-9]+$/', $ext) !== 1)) {
            throw new BatcheditException('err_invreq');
        }

        return self::getCacheDir() . '/' . $name . ($ext !== '' ? '.' . $ext : '');
    }

    /**
     *
     */
    public function __construct($expirationTime)
    {
        $this->expirationTime = $expirationTime;

        io_mkdir_p(self::getCacheDir());
    }

    /**
     *
     */
    public function __destruct()
    {
        $this->prune();
    }

    /**
     *
     */
    public function save($id, $name, $data)
    {
        $target = self::getFileName($id, $name);
        $tmp = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (io_saveFile($tmp, serialize($data))) {
            if (!io_rename($tmp, $target)) {
                @unlink($tmp);
            }
        } else {
            @unlink($tmp);
        }
    }

    /**
     *
     */
    public function load($id, $name)
    {
        $file = self::getFileName($id, $name);
        if (!is_file($file)) {
            return false;
        }
        $raw = io_readFile($file, false);
        if ($raw === '') {
            return false;
        }

        return @unserialize($raw, ['allowed_classes' => self::ALLOWED_CLASSES]);
    }

    /**
     *
     */
    public function isValid($id)
    {
        global $conf;

        $propsTime = @filemtime(self::getFileName($id, 'props'));
        $matchesTime = @filemtime(self::getFileName($id, 'matches'));

        if ($propsTime === false || $matchesTime === false) {
            return false;
        }

        $now = time();

        if ($propsTime + $this->expirationTime < $now || $matchesTime + $this->expirationTime < $now) {
            return false;
        }

        $changeLogTime = @filemtime($conf['changelog']);

        if ($changeLogTime !== false && ($changeLogTime > $propsTime || $changeLogTime > $matchesTime)) {
            return false;
        }

        return true;
    }

    /**
     *
     */
    public function expire($id)
    {
        @unlink(self::getFileName($id, 'props'));
        @unlink(self::getFileName($id, 'matches'));
        @unlink(self::getFileName($id, 'progress'));
        @unlink(self::getFileName($id, 'cancel'));
    }

    /**
     *
     */
    private function prune()
    {
        $marker = self::getCacheDir() . '/_prune';
        $lastPrune = @filemtime($marker);
        $now = time();

        if ($lastPrune !== false && $lastPrune + self::PRUNE_PERIOD > $now) {
            return;
        }

        $directory = new GlobIterator(self::getCacheDir() . '/*.*');
        $expired = [];

        foreach ($directory as $fileInfo) {
            if ($fileInfo->getMTime() + $this->expirationTime < $now) {
                $stem = pathinfo($fileInfo->getFilename(), PATHINFO_FILENAME);
                if (self::isValidSessionId($stem)) {
                    $expired[$stem] = true;
                }
            }
        }

        foreach ($expired as $id => $dummy) {
            $this->expire($id);
        }

        @touch($marker);
    }
}

class BatcheditSession
{
    private $id;
    private $error;
    private $warnings;
    private $pages;
    private $matches;
    private $edits;
    private $cache;

    private static $persistentWarnings = [
        'war_nomatches',
        'war_searchlimit'
    ];

    /**
     *
     */
    public function __construct($expirationTime)
    {
        $this->id = $this->generateId();
        $this->error = null;
        $this->warnings = [];
        $this->pages = [];
        $this->matches = 0;
        $this->edits = 0;
        $this->cache = new BatcheditSessionCache($expirationTime);
    }

    /**
     *
     */
    public function setId($id)
    {
        if (!is_string($id) || !BatcheditSessionCache::isValidSessionId($id)) {
            $this->id = $this->generateId();
            return;
        }

        $this->id = $id;

        @unlink(BatcheditSessionCache::getFileName($id, 'cancel'));
    }

    /**
     *
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     *
     */
    public function load($request, $config)
    {
        $this->setId($request->getSessionId());

        if (!$this->cache->isValid($this->id)) {
            return false;
        }

        $properties = $this->loadArray('props');

        if (!is_array($properties) || !empty(array_diff_assoc($properties, $this->getProperties($request, $config)))) {
            return false;
        }

        $matches = $this->loadArray('matches');

        if (!is_array($matches)) {
            return false;
        }

        [$warnings, $this->matches, $this->pages] = $matches;

        $this->warnings = array_filter(
            $warnings,
            fn($message) => in_array($message->getId(), self::$persistentWarnings)
        );

        return true;
    }

    /**
     *
     */
    public function save($request, $config)
    {
        $this->saveArray('props', $this->getProperties($request, $config));
        $this->saveArray('matches', [$this->warnings, $this->matches, $this->pages]);
    }

    /**
     *
     */
    public function expire()
    {
        $this->cache->expire($this->id);
    }

    /**
     *
     */
    public function setError($error)
    {
        $this->error = new BatcheditErrorMessage($error->getArguments());
        $this->pages = [];
        $this->matches = 0;
        $this->edits = 0;
    }

    /**
     * Accepts BatcheditException instance or message id followed by optional arguments.
     */
    public function addWarning($warning)
    {
        if ($warning instanceof BatcheditException) {
            $this->warnings[] = new BatcheditWarningMessage($warning->getArguments());
        } else {
            $this->warnings[] = new BatcheditWarningMessage(func_get_args());
        }
    }

    /**
     *
     */
    public function getMessages()
    {
        if ($this->error != null) {
            return [$this->error];
        }

        return $this->warnings;
    }

    /**
     *
     */
    public function addPage($page)
    {
        $this->pages[$page->getId()] = $page;
        $this->matches += count($page->getMatches());
    }

    /**
     *
     */
    public function getPages()
    {
        return $this->pages;
    }

    /**
     *
     */
    public function getCachedPages()
    {
        if (!$this->cache->isValid($this->id)) {
            return [];
        }

        $matches = $this->loadArray('matches');

        return is_array($matches) ? $matches[2] : [];
    }

    /**
     *
     */
    public function getPageCount()
    {
        return count($this->pages);
    }

    /**
     *
     */
    public function getMatchCount()
    {
        return $this->matches;
    }

    /**
     *
     */
    public function addEdits($edits)
    {
        $this->edits += $edits;
    }

    /**
     *
     */
    public function getEditCount()
    {
        return $this->edits;
    }

    /**
     *
     */
    private function generateId()
    {
        return bin2hex(random_bytes(16));
    }

    /**
     *
     */
    private function getProperties($request, $config)
    {
        global $USERINFO;

        $properties = [];

        $properties['username'] = $USERINFO['name'] ?? '';
        $properties['usermail'] = $USERINFO['mail'] ?? '';
        $properties['namespace'] = $request->getNamespace();
        $properties['regexp'] = $request->getRegexp();
        $properties['replacement'] = $request->getReplacement();
        $properties['searchlimit'] = $config->getConf('searchlimit') ? $config->getConf('searchmax') : 0;
        $properties['matchctx'] = $config->getConf('matchctx')
            ? $config->getConf('ctxchars') . ',' . $config->getConf('ctxlines')
            : 0;
        $properties['tplpatterns'] = $config->getConf('tplpatterns');

        return $properties;
    }

    /**
     *
     */
    private function saveArray($name, $array)
    {
        $this->cache->save($this->id, $name, $array);
    }

    /**
     *
     */
    private function loadArray($name)
    {
        return $this->cache->load($this->id, $name);
    }
}

abstract class BatcheditMarkPolicy
{
    protected $pages;

    /**
     *
     */
    public function __construct($pages)
    {
        $this->pages = $pages;
    }

    /**
     *
     */
    abstract public function markMatch($pageId, $offset);
}

class BatcheditMarkPolicyVerifyBoth extends BatcheditMarkPolicy
{
    protected $cache;

    /**
     *
     */
    public function __construct($pages, $cache)
    {
        parent::__construct($pages);

        $this->cache = $cache;
    }

    /**
     *
     */
    public function markMatch($pageId, $offset)
    {
        if (!array_key_exists($pageId, $this->pages) || !array_key_exists($pageId, $this->cache)) {
            return;
        }

        $matches = $this->pages[$pageId]->getMatches();
        $cache = $this->cache[$pageId]->getMatches();

        if (!array_key_exists($offset, $matches) || !array_key_exists($offset, $cache)) {
            return;
        }

        if ($this->compareMatches($matches[$offset], $cache[$offset])) {
            $this->pages[$pageId]->markMatch($offset);
        }
    }

    /**
     *
     */
    protected function compareMatches($match, $cache)
    {
        return $match->getOriginalText() === $cache->getOriginalText() &&
                $match->getReplacedText() === $cache->getReplacedText();
    }
}

class BatcheditMarkPolicyVerifyMatched extends BatcheditMarkPolicyVerifyBoth
{
    /**
     *
     */
    protected function compareMatches($match, $cache)
    {
        return $match->getOriginalText() === $cache->getOriginalText();
    }
}

class BatcheditMarkPolicyVerifyOffset extends BatcheditMarkPolicy
{
    /**
     *
     */
    public function markMatch($pageId, $offset)
    {
        if (array_key_exists($pageId, $this->pages)) {
            $this->pages[$pageId]->markMatch($offset);
        }
    }
}

class BatcheditMarkPolicyVerifyContext extends BatcheditMarkPolicy
{
    /**
     *
     */
    public function markMatch($pageId, $offset)
    {
        if (!array_key_exists($pageId, $this->pages)) {
            return;
        }

        if (array_key_exists($offset, $this->pages[$pageId]->getMatches())) {
            $this->pages[$pageId]->markMatch($offset);

            return;
        }

        $minDelta = PHP_INT_MAX;
        $minOffset = -1;

        foreach ($this->pages[$pageId]->getMatches() as $match) {
            $matchOffset = $match->getPageOffset();

            if ($offset < $matchOffset - strlen($match->getContextBefore())) {
                continue;
            }

            if ($offset >= $matchOffset + strlen($match->getOriginalText()) + strlen($match->getContextAfter())) {
                continue;
            }

            $delta = abs($matchOffset - $offset);

            if ($delta >= $minDelta) {
                break;
            }

            $minDelta = $delta;
            $minOffset = $matchOffset;
        }

        if ($minDelta != PHP_INT_MAX) {
            $this->pages[$pageId]->markMatch($minOffset);
        }
    }
}

class BatcheditProgress
{
    public const UNKNOWN = 0;
    public const SEARCH = 1;
    public const APPLY = 2;
    public const SCALE = 1000;
    public const SAVE_PERIOD = 0.25;

    private $fileName;
    private $operation;
    private $range;
    private $progress;
    private $lastSave;

    /**
     *
     */
    public function __construct($sessionId, $operation = self::UNKNOWN, $range = 0)
    {
        $this->fileName = BatcheditSessionCache::getFileName($sessionId, 'progress');
        $this->operation = $operation;
        $this->range = $range;
        $this->progress = 0;
        $this->lastSave = 0;

        if ($this->operation != self::UNKNOWN && $this->range > 0) {
            $this->save();
        }
    }

    /**
     *
     */
    public function update($progressDelta = 1)
    {
        $this->progress += $progressDelta;

        if (microtime(true) > $this->lastSave + self::SAVE_PERIOD) {
            $this->save();
        }
    }

    /**
     *
     */
    public function get()
    {
        $progress = @filesize($this->fileName);

        if ($progress === false) {
            return [self::UNKNOWN, 0];
        }

        if ($progress <= self::SCALE) {
            return [self::SEARCH, $progress];
        }

        return [self::APPLY, $progress - self::SCALE];
    }

    /**
     *
     */
    private function save()
    {
        $progress = max(round(self::SCALE * $this->progress / $this->range), 1);

        if ($this->operation == self::APPLY) {
            $progress += self::SCALE;
        }

        @file_put_contents($this->fileName, str_pad('', $progress, '.'));

        $this->lastSave = microtime(true);
    }
}

class BatcheditEngine
{
    public const VERIFY_BOTH = 1;
    public const VERIFY_MATCHED = 2;
    public const VERIFY_OFFSET = 3;
    public const VERIFY_CONTEXT = 4;

    // These constants are used to take into account the time that plugin spends outside
    // of the engine. For example, this can be time spent by DokuWiki itself, time for
    // request parsing, session loading and saving, etc.
    public const NON_ENGINE_TIME_RATIO = 0.1;
    public const NON_ENGINE_TIME_MAX = 5;

    private $session;
    private $startTime;
    private $timeLimit;

    /**
     *
     */
    public static function cancelOperation($sessionId)
    {
        @touch(BatcheditSessionCache::getFileName($sessionId, 'cancel'));
    }

    /**
     *
     */
    public function __construct($session)
    {
        $this->session = $session;
        $this->startTime = time();
        $this->timeLimit = $this->getTimeLimit();
    }

    /**
     *
     */
    public function findMatches(
        $namespace,
        $regexp,
        $replacement,
        $limit,
        $contextChars,
        $contextLines,
        $applyTemplatePatterns
    ) {
        $index = $this->getPageIndex($namespace);
        $progress = new BatcheditProgress($this->session->getId(), BatcheditProgress::SEARCH, count($index));

        foreach ($index as $pageId) {
            $page = new BatcheditPage(trim($pageId));
            $interrupted = $page->findMatches(
                $regexp,
                $replacement,
                $limit - $this->session->getMatchCount(),
                $contextChars,
                $contextLines,
                $applyTemplatePatterns
            );

            if (count($page->getMatches()) > 0) {
                $this->session->addPage($page);
            }

            $progress->update();

            if ($interrupted) {
                $this->session->addWarning('war_searchlimit');
                break;
            }

            if ($this->isOperationTimedOut()) {
                $this->session->addWarning('war_timeout');
                break;
            }

            if ($this->isOperationCancelled()) {
                $this->session->addWarning('war_cancelled');
                break;
            }
        }

        if ($this->session->getMatchCount() == 0) {
            $this->session->addWarning('war_nomatches');
        }
    }

    /**
     *
     */
    public function markRequestedMatches($request, $policy = self::VERIFY_OFFSET)
    {
        switch ($policy) {
            case self::VERIFY_BOTH:
                $policy = new BatcheditMarkPolicyVerifyBoth(
                    $this->session->getPages(),
                    $this->session->getCachedPages()
                );
                break;

            case self::VERIFY_MATCHED:
                $policy = new BatcheditMarkPolicyVerifyMatched(
                    $this->session->getPages(),
                    $this->session->getCachedPages()
                );
                break;

            case self::VERIFY_OFFSET:
                $policy = new BatcheditMarkPolicyVerifyOffset($this->session->getPages());
                break;

            case self::VERIFY_CONTEXT:
                $policy = new BatcheditMarkPolicyVerifyContext($this->session->getPages());
                break;
        }

        foreach ($request as $matchId) {
            if (!is_string($matchId) || !str_contains($matchId, '#')) {
                continue;
            }
            [$pageId, $offset] = explode('#', $matchId, 2);

            $policy->markMatch($pageId, $offset);
        }
    }

    /**
     *
     */
    public function applyMatches($summary, $minorEdit)
    {
        $progress = new BatcheditProgress(
            $this->session->getId(),
            BatcheditProgress::APPLY,
            array_reduce(
                $this->session->getPages(),
                fn($marks, $page) => $marks + ($page->hasMarkedMatches() && $page->hasUnappliedMatches() ? 1 : 0),
                0
            )
        );

        foreach ($this->session->getPages() as $page) {
            if (!$page->hasMarkedMatches() || !$page->hasUnappliedMatches()) {
                continue;
            }

            try {
                $this->session->addEdits($page->applyMatches($summary, $minorEdit));
            } catch (BatcheditPageApplyException $error) {
                $this->session->addWarning($error);
            }

            $progress->update();

            if ($this->isOperationTimedOut()) {
                $this->session->addWarning('war_timeout');
                break;
            }

            if ($this->isOperationCancelled()) {
                $this->session->addWarning('war_cancelled');
                break;
            }
        }
    }

    /**
     *
     */
    private function getPageIndex($namespace)
    {
        global $conf;

        if (!@file_exists($conf['indexdir'] . '/page.idx')) {
            throw new BatcheditException('err_idxaccess');
        }

        $indexer = new Indexer();
        $index = $indexer->getAllPages(true);

        if (count($index) == 0) {
            throw new BatcheditException('err_emptyidx');
        }

        if ($namespace != '') {
            $positiveFilter = [];
            $negativeFilter = [];

            foreach (explode(',', $namespace) as $ns) {
                $negative = false;

                if ($ns[0] == '-') {
                    $negative = true;
                    $ns = substr($ns, 1);
                }

                if ($ns == ':') {
                    $ns = "[^:]+$";
                } else {
                    $ns = preg_quote($ns, "\033");
                }

                if ($negative) {
                    $negativeFilter[] = $ns;
                } else {
                    $positiveFilter[] = $ns;
                }
            }

            if ($positiveFilter !== []) {
                $positiveFilter = "\033^(?:" . implode('|', $positiveFilter) . ")\033";
            }

            if ($negativeFilter !== []) {
                $negativeFilter = "\033^(?:" . implode('|', $negativeFilter) . ")\033";
            }

            $index = array_filter($index, function ($pageId) use ($positiveFilter, $negativeFilter) {
                $matched = true;

                if (!empty($positiveFilter)) {
                    $matched = preg_match($positiveFilter, $pageId) === 1;
                }

                if ($matched && !empty($negativeFilter)) {
                    return preg_match($negativeFilter, $pageId) === 0;
                }

                return $matched;
            });

            if (count($index) == 0) {
                throw new BatcheditEmptyNamespaceException($namespace);
            }
        }

        return $index;
    }

    /**
     *
     */
    private function getTimeLimit()
    {
        $timeLimit = (int)ini_get('max_execution_time');
        if ($timeLimit <= 0) {
            return 0;
        }
        $timeLimit -= ceil(min($timeLimit * self::NON_ENGINE_TIME_RATIO, self::NON_ENGINE_TIME_MAX));

        return $timeLimit;
    }

    /**
     *
     */
    private function isOperationTimedOut()
    {
        if ($this->timeLimit <= 0) {
            return false;
        }
        // On different systems max_execution_time can be used in diffenent ways: it can track
        // either real time or only user time excluding all system calls. Here we enforce real
        // time limit, which could be more strict then what PHP would do, but is easier to
        // implement in a cross-platform way and easier for a user to understand.
        return time() - $this->startTime >= $this->timeLimit;
    }

    /**
     *
     */
    private function isOperationCancelled()
    {
        return file_exists(BatcheditSessionCache::getFileName($this->session->getId(), 'cancel'));
    }
}
