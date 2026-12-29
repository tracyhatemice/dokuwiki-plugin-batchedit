<?php

namespace dokuwiki\plugin\batchedit\test;

use DokuWikiTest;

/**
 * Security, hardening, and performance regression tests for batchedit plugin
 *
 * @group plugin_batchedit
 * @group plugins
 */
class SecurityHardeningTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['batchedit'];

    public function setUp(): void
    {
        parent::setUp();

        global $conf, $USERINFO, $INPUT;
        $conf['superuser'] = 'adminuser';
        $conf['useacl'] = 1;
        $_SERVER['REMOTE_USER'] = 'adminuser';
        $INPUT->server->set('REMOTE_USER', 'adminuser');
        $USERINFO = ['name' => 'Admin', 'mail' => 'admin@example.com', 'grps' => ['admin', 'user']];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_COOKIE = [];
    }

    protected function resetInputFromGlobals(): void
    {
        global $INPUT;
        $INPUT = new \dokuwiki\Input\Input();
        $INPUT->server->set('REMOTE_USER', $_SERVER['REMOTE_USER'] ?? '');
        $INPUT->server->set('REQUEST_METHOD', $_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public function testGetRequestCannotTriggerApplyOrPreview(): void
    {
        saveWikiText('batchedit_csrf_page', 'Hello oldword here', 'init');
        (new \dokuwiki\Search\Indexer())->addPage('batchedit_csrf_page');

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_REQUEST = [
            'do' => 'admin',
            'page' => 'batchedit',
            'cmd' => ['apply' => '1'],
            'searchmode' => 'text',
            'namespace' => '',
            'search' => 'oldword',
            'replace' => 'newword',
            'summary' => 'csrf test',
            'apply' => json_encode(['batchedit_csrf_page#6']),
            'sectok' => getSecurityToken(),
        ];
        $_GET = $_REQUEST;
        $_POST = [];
        $this->resetInputFromGlobals();

        $admin = new \admin_plugin_batchedit();
        $admin->handle();

        $this->assertSame('Hello oldword here', rawWiki('batchedit_csrf_page'));
    }

    public function testPostApplyRejectedWithoutValidSecurityToken(): void
    {
        saveWikiText('bepostns:p', 'Hello oldword here', 'init');
        (new \dokuwiki\Search\Indexer())->addPage('bepostns:p');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'cmd' => ['apply' => '1'],
            'searchmode' => 'regexp',
            'advregexp' => 'on',
            'namespace' => 'bepostns',
            'search' => 'oldword',
            'replace' => 'newword',
            'summary' => 'csrf test',
            'apply' => json_encode(['bepostns:p#6']),
            'sectok' => 'invalid-token',
        ];
        // Also verify GET sectok cannot satisfy POST CSRF check
        $_GET = ['sectok' => getSecurityToken()];
        $_REQUEST = array_merge($_GET, $_POST);
        $this->resetInputFromGlobals();

        $admin = new \admin_plugin_batchedit();
        $admin->handle();

        $this->assertSame('Hello oldword here', rawWiki('bepostns:p'));
        $this->assertSame('text', $admin->getConfig()->getConf('searchmode'), 'Forged POST must not mutate config');
        $this->assertFalse($admin->getConfig()->getConf('advregexp'), 'Forged POST must not mutate config');
        $this->assertTrue($admin->getConfig()->getConf('checksummary'), 'Forged POST must not mutate config');

        // With valid POST sectok, the same POST applies the edit
        $_GET = [];
        $_POST['searchmode'] = 'text';
        unset($_POST['advregexp']);
        $_POST['sectok'] = getSecurityToken();
        $_REQUEST = $_POST;
        $this->resetInputFromGlobals();

        $adminValid = new \admin_plugin_batchedit();
        $adminValid->handle();

        $this->assertSame('Hello newword here', rawWiki('bepostns:p'));
    }

    public function testPrintBeginningEmitsSecurityToken(): void
    {
        $admin = new \admin_plugin_batchedit();
        $ui = new \BatcheditInterface($admin);

        ob_start();
        $ui->printBeginning('0123456789abcdef0123456789abcdef');
        $html = ob_get_clean();

        $this->assertStringContainsString('name="sectok"', $html);
    }

    public function testServerCancelRequiresAdminPostAndValidSectok(): void
    {
        global $USERINFO;
        $sid = '0123456789abcdef0123456789abcdef';
        $cancelFile = \BatcheditSessionCache::getFileName($sid, 'cancel');
        @unlink($cancelFile);

        $action = new \action_plugin_batchedit();
        $server = new \BatcheditServer($action);

        // 1. Non-admin denied even if ACL on start is permissive
        $_SERVER['REMOTE_USER'] = 'regularuser';
        $USERINFO = ['name' => 'User', 'mail' => 'u@example.com', 'grps' => ['user']];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['command' => 'cancel', 'session' => $sid, 'sectok' => getSecurityToken()];
        $_REQUEST = $_POST;
        $this->resetInputFromGlobals();

        ob_start();
        $server->handle();
        $out = ob_get_clean();
        $this->assertStringContainsString('Access denied', $out);
        $this->assertFileDoesNotExist($cancelFile);

        // 2. Admin GET cancel rejected
        $_SERVER['REMOTE_USER'] = 'adminuser';
        $USERINFO = ['name' => 'Admin', 'mail' => 'admin@example.com', 'grps' => ['admin', 'user']];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $_REQUEST = ['command' => 'cancel', 'session' => $sid, 'sectok' => getSecurityToken()];
        $this->resetInputFromGlobals();

        ob_start();
        $server->handle();
        ob_end_clean();
        $this->assertFileDoesNotExist($cancelFile);

        // 3. Admin POST cancel with invalid sectok rejected
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['command' => 'cancel', 'session' => $sid, 'sectok' => 'bad-token'];
        $_REQUEST = $_POST;
        $this->resetInputFromGlobals();

        ob_start();
        $server->handle();
        ob_end_clean();
        $this->assertFileDoesNotExist($cancelFile);

        // 4. Admin POST cancel with valid sectok succeeds
        $_POST['sectok'] = getSecurityToken();
        $_REQUEST = $_POST;
        $this->resetInputFromGlobals();

        ob_start();
        $server->handle();
        ob_end_clean();
        $this->assertFileExists($cancelFile);
        @unlink($cancelFile);
    }

    public function testSessionIdTraversalRejectedByRequestSessionAndCache(): void
    {
        global $conf;
        $canary = $conf['cachedir'] . '/outside_canary.cancel';
        file_put_contents($canary, 'keep');

        try {
            $session = new \BatcheditSession(300);
            $session->setId('../outside_canary');
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $session->getId());
            $this->assertFileExists($canary, 'Traversal session ID must not unlink files outside batchedit cache');

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'cmd' => ['preview' => '1'],
                'searchmode' => 'text',
                'namespace' => '',
                'search' => 'foo',
                'replace' => 'bar',
                'summary' => '',
                'session' => '../../etc/passwd',
            ];
            $_REQUEST = $_POST;
            $this->resetInputFromGlobals();
            $req = new \BatcheditRequest(new \BatcheditConfig());
            $this->assertSame('', $req->getSessionId());

            $this->expectException(\BatcheditException::class);
            \BatcheditSessionCache::getFileName('../outside_canary', 'props');
        } finally {
            @unlink($canary);
        }
    }

    public function testSessionCacheRestrictsUnserializeClassesAndRoundTripsWithoutSerializable(): void
    {
        // Classes must not implement deprecated Serializable interface
        $this->assertNotContains(\Serializable::class, class_implements(\BatcheditMatch::class));
        $this->assertNotContains(\Serializable::class, class_implements(\BatcheditPage::class));
        $this->assertNotContains(\Serializable::class, class_implements(\BatcheditMessage::class));

        $sid = 'abcdef0123456789abcdef0123456789';
        $cache = new \BatcheditSessionCache(300);

        // 1. Disallowed arbitrary class must not be instantiated
        $gadget = new \ArrayObject(['evil' => true]);
        file_put_contents(\BatcheditSessionCache::getFileName($sid, 'matches'), serialize([$gadget]));
        $loaded = $cache->load($sid, 'matches');
        $this->assertIsArray($loaded);
        $this->assertNotInstanceOf(\ArrayObject::class, $loaded[0]);

        // 2. Valid BatcheditPage / BatcheditMatch / BatcheditErrorMessage round-trip cleanly
        $page = new \BatcheditPage('test:page');
        $match = new \BatcheditMatch('Hello foo world', 6, 'foo', "\033foo\033", 'bar', 10, 2);
        $msg = new \BatcheditErrorMessage(['err_invreq']);

        $cache->save($sid, 'matches', [$page, $match, $msg]);
        $roundTripped = $cache->load($sid, 'matches');
        $this->assertInstanceOf(\BatcheditPage::class, $roundTripped[0]);
        $this->assertSame('test:page', $roundTripped[0]->getId());
        $this->assertInstanceOf(\BatcheditMatch::class, $roundTripped[1]);
        $this->assertSame('bar', $roundTripped[1]->getReplacedText());
        $this->assertInstanceOf(\BatcheditErrorMessage::class, $roundTripped[2]);
        $this->assertSame('err_invreq', $roundTripped[2]->getId());

        $cache->expire($sid);
    }

    public function testInterfaceEscapesSessionIdMessageArgsAndTextareaHeight(): void
    {
        $admin = new \admin_plugin_batchedit();
        $ui = new \BatcheditInterface($admin);
        $config = new \BatcheditConfig();
        $ui->configure($config);

        ob_start();
        $ui->printBeginning('abc" autofocus onfocus="alert(1)');
        $beginHtml = ob_get_clean();
        $this->assertStringNotContainsString('" autofocus', $beginHtml);
        $this->assertStringContainsString('&quot;', $beginHtml);

        ob_start();
        $ui->printMessages([
            new \BatcheditErrorMessage(['err_emptyns', '"><script>alert(1)</script>']),
            new \BatcheditWarningMessage(['war_pagelock', 'page<x>', 'user"y']),
        ]);
        $msgHtml = ob_get_clean();
        $this->assertStringContainsString('<b>Error:</b>', $msgHtml);
        $this->assertStringNotContainsString('<script>', $msgHtml);
        $this->assertStringNotContainsString('page<x>', $msgHtml);
        $this->assertStringContainsString('&lt;script&gt;', $msgHtml);

        // Unvalidated GET searchheight/replaceheight must never break out of style attribute
        $_REQUEST['searchheight'] = '100px" onmouseover="alert(1)';
        $_REQUEST['replaceheight'] = '100px" onfocus="alert(2)';
        ob_start();
        $ui->printMainForm(false);
        $formHtml = ob_get_clean();
        $this->assertStringNotContainsString('onmouseover', $formHtml);
        $this->assertStringNotContainsString('onfocus', $formHtml);

        // Valid configured height renders cleanly
        $config->update(['searchheight' => 250]);
        $ui->configure($config);
        ob_start();
        $ui->printMainForm(false);
        $formHtml2 = ob_get_clean();
        $this->assertStringContainsString('height: 250px;', $formHtml2);
    }

    public function testConfigLoadIntegerEnforcesUpperBounds(): void
    {
        $config = new \BatcheditConfig();
        $config->update([
            'ctxchars' => 999999,
            'ctxlines' => 99999,
            'searchmax' => 9999999,
            'searchheight' => 999999,
            'replaceheight' => 999999,
        ]);

        $this->assertSame(500, $config->getConf('ctxchars'));
        $this->assertSame(50, $config->getConf('ctxlines'));
        $this->assertSame(10000, $config->getConf('searchmax'));
        $this->assertSame(2000, $config->getConf('searchheight'));
        $this->assertSame(2000, $config->getConf('replaceheight'));
    }

    public function testActionHooksIgnoreNonAdmins(): void
    {
        global $USERINFO;
        $_SERVER['REMOTE_USER'] = 'regularuser';
        $USERINFO = ['name' => 'User', 'mail' => 'u@example.com', 'grps' => ['user']];
        $this->resetInputFromGlobals();

        $action = new \action_plugin_batchedit();
        $data = ['link' => [], 'script' => []];
        $event = new \dokuwiki\Extension\Event('TPL_METAHEADER_OUTPUT', $data);
        $action->onBeforeMetaheaderOutput($event, null);

        $this->assertSame([], $data['link']);
        $this->assertSame([], $data['script']);
    }

    public function testNamespaceFilterQuotesRegexMetacharacters(): void
    {
        saveWikiText('a.b:target', 'needle', 'init');
        saveWikiText('axb:other', 'needle', 'init');
        $indexer = new \dokuwiki\Search\Indexer();
        $indexer->addPage('a.b:target');
        $indexer->addPage('axb:other');

        $session = new \BatcheditSession(300);
        $engine = new \BatcheditEngine($session);
        $engine->findMatches('a.b:', "\033needle\033", 'repl', -1, 0, 0, false);

        $pageIds = array_keys($session->getPages());
        $this->assertContains('a.b:target', $pageIds);
        $this->assertNotContains('axb:other', $pageIds);
    }

    public function testSearchRegexpEscapesDelimiterAndThrowsOnPregReplaceError(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'cmd' => ['preview' => '1'],
            'searchmode' => 'text',
            'namespace' => '',
            'search' => "foo\033bar",
            'replace' => 'baz',
            'summary' => '',
        ];
        $_REQUEST = $_POST;
        $this->resetInputFromGlobals();
        $req = new \BatcheditRequest(new \BatcheditConfig());
        $this->assertSame(1, preg_match($req->getRegexp(), "hello foo\033bar world"));

        // Non-advanced regex mode must escape \033 delimiter
        $_POST['searchmode'] = 'regexp';
        $_POST['search'] = "foo\033bar";
        $_REQUEST = $_POST;
        $this->resetInputFromGlobals();
        $req2 = new \BatcheditRequest(new \BatcheditConfig());
        $this->assertSame(1, preg_match($req2->getRegexp(), "foo\033bar"));

        // preg_replace returning null (invalid UTF-8 under /u) must throw BatcheditException('err_pregfailed')
        $this->expectException(\BatcheditException::class);
        new \BatcheditMatch("bad\xC3\x28text", 0, "bad\xC3\x28text", "\033bad\033u", 'ok', 0, 0);
    }

    public function testApplyMatchesUnlocksPageOnExceptionAndUsesStrictStringComparison(): void
    {
        saveWikiText('belock:p', '007', 'init');
        $page = new \BatcheditPage('belock:p');
        $page->findMatches("\033007\033", '008', -1, 0, 0, false);
        $page->markMatch(0);

        // Mutate page to numeric-equivalent "7" (loose != would treat "007" == "7"!)
        io_saveFile(wikiFN('belock:p'), '7');

        $caught = null;
        try {
            $page->applyMatches('summary', false);
        } catch (\BatcheditMatchApplyException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(\BatcheditMatchApplyException::class, $caught);
        $this->assertFalse(checklock('belock:p'), 'Page lock must be released on apply exception');
        $this->assertSame('7', rawWiki('belock:p'));

        // Verify mark policies also use strict comparison
        saveWikiText('belock:cmp1', '007', 'init');
        saveWikiText('belock:cmp2', '7', 'init');
        $p1 = new \BatcheditPage('belock:cmp1');
        $p1->findMatches("\033007\033", '008', -1, 0, 0, false);
        $p2 = new \BatcheditPage('belock:cmp2');
        $p2->findMatches("\0337\033", '008', -1, 0, 0, false);

        $policyBoth = new \BatcheditMarkPolicyVerifyBoth(['belock:cmp' => $p1], ['belock:cmp' => $p2]);
        $policyBoth->markMatch('belock:cmp', 0);
        $this->assertFalse($p1->hasMarkedMatches());

        $policyMatched = new \BatcheditMarkPolicyVerifyMatched(['belock:cmp' => $p1], ['belock:cmp' => $p2]);
        $policyMatched->markMatch('belock:cmp', 0);
        $this->assertFalse($p1->hasMarkedMatches());
    }

    public function testMarkRequestedMatchesIgnoresMalformedIdsAndUnlimitedTimeoutScansAllPages(): void
    {
        saveWikiText('betimeout:p1', 'target_token', 'init');
        saveWikiText('betimeout:p2', 'target_token', 'init');
        saveWikiText('betimeout:p3', 'target_token', 'init');
        $indexer = new \dokuwiki\Search\Indexer();
        $indexer->addPage('betimeout:p1');
        $indexer->addPage('betimeout:p2');
        $indexer->addPage('betimeout:p3');

        // CLI PHP has max_execution_time = 0; all 3 pages must be scanned without premature timeout
        $session = new \BatcheditSession(300);
        $engine = new \BatcheditEngine($session);
        $engine->findMatches('betimeout:', "\033target_token\033", 'replaced', -1, 0, 0, false);

        $this->assertCount(3, $session->getPages());

        // Malformed match IDs without '#' or non-string entries must not trigger PHP warnings
        $engine->markRequestedMatches(['no_hash_here', 12345, 'betimeout:p1#0']);
        $pages = $session->getPages();
        $this->assertTrue($pages['betimeout:p1']->hasMarkedMatches());
    }

    public function testCropContextAccurateOnLargeUtf8Page(): void
    {
        $prefix = str_repeat('你好世界', 5000); // 60 KB UTF-8 prefix
        $suffix = str_repeat('测试内容', 5000); // 60 KB UTF-8 suffix
        $text = $prefix . 'MATCH' . $suffix;
        $offset = strlen($prefix);

        $match = new \BatcheditMatch($text, $offset, 'MATCH', "\033MATCH\033", 'REPL', 10, 3);
        $before = $match->getContextBefore();
        $after = $match->getContextAfter();

        $this->assertTrue(mb_check_encoding($before, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($after, 'UTF-8'));
        $this->assertSame(10, mb_strlen($before, 'UTF-8'));
        $this->assertSame(10, mb_strlen($after, 'UTF-8'));
        $this->assertSame('世界你好世界你好世界', $before);
        $this->assertSame('测试内容测试内容测试', $after);
    }
}
