<?php

/**
 * Plugin BatchEdit: User interface
 *
 * @license    GPL 2 (http://www.gnu.org/licenses/gpl.html)
 * @author     Mykola Ostrovskyy <dwpforge@gmail.com>
 */

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
class BatcheditMessage
{
    public const ERROR = 1;
    public const WARNING = 2;

    public $type;
    public $data;

    /**
     *
     */
    public function getClass()
    {
        return match ($this->type) {
            self::ERROR => 'error',
            self::WARNING => 'notify',
            default => '',
        };
    }

    /**
     *
     */
    public function getFormatId()
    {
        return match ($this->type) {
            self::ERROR => 'msg_error',
            self::WARNING => 'msg_warning',
            default => '',
        };
    }

    /**
     *
     */
    public function getId()
    {
        return $this->data[0];
    }

    /**
     *
     */
    public function __serialize(): array
    {
        return [$this->type, $this->data];
    }

    /**
     *
     */
    public function __unserialize(array $data): void
    {
        [$this->type, $this->data] = $data;
    }
}

class BatcheditErrorMessage extends BatcheditMessage
{
    /**
     * Accepts message array that starts with message id followed by optional arguments.
     */
    public function __construct($message)
    {
        $this->type = self::ERROR;
        $this->data = $message;
    }
}

class BatcheditWarningMessage extends BatcheditMessage
{
    /**
     * Accepts message array that starts with message id followed by optional arguments.
     */
    public function __construct($message)
    {
        $this->type = self::WARNING;
        $this->data = $message;
    }
}

class BatcheditInterface
{
    private $plugin;
    private $config;
    private $svgCache;

    /**
     *
     */
    public function __construct($plugin)
    {
        $this->plugin = $plugin;
        $this->config = null;
        $this->svgCache = [];
    }

    /**
     *
     */
    public function configure($config)
    {
        $this->config = $config;
        foreach ($config->getConfig() as $id => $value) {
            if (!empty($value) || $value === 0) {
                $_REQUEST[$id] = $value;
            } else {
                unset($_REQUEST[$id]);
            }
        }
    }

    /**
     *
     */
    public function printBeginning($sessionId)
    {
        echo '<!-- batchedit -->';
        echo '<div id="batchedit">';

        $this->printJavascriptLang();

        echo '<form method="post">';
        formSecurityToken();
        echo '<input type="hidden" name="session" value="' . hsc((string)$sessionId) . '" />';
    }

    /**
     *
     */
    public function printEnding()
    {
        echo '</form>';
        echo '</div>';
        echo '<!-- /batchedit -->';
    }

    /**
     *
     */
    public function printMessages($messages)
    {
        if (empty($messages)) {
            return;
        }

        echo '<div id="be-messages">';

        foreach ($messages as $message) {
            $args = $message->data;
            for ($i = 1, $len = count($args); $i < $len; $i++) {
                $args[$i] = hsc((string)$args[$i]);
            }
            echo '<div class="' . hsc($message->getClass()) . '">';
            echo $this->getLang($message->getFormatId(), $this->getLang(...$args));
            echo '</div>';
        }

        echo '</div>';
    }

    /**
     *
     */
    public function printTotalStats($command, $matchCount, $pageCount, $editCount)
    {
        $matches = $this->getLangPlural('sts_matches', $matchCount);
        $pages = $this->getLangPlural('sts_pages', $pageCount);

        switch ($command) {
            case BatcheditRequest::COMMAND_PREVIEW:
                $stats = $this->getLang('sts_preview', $matches, $pages);
                break;

            case BatcheditRequest::COMMAND_APPLY:
                $edits = $this->getLangPlural('sts_edits', $editCount);
                $stats = $this->getLang('sts_apply', $matches, $pages, $edits);
                break;
        }

        echo '<div id="be-totalstats"><div>';

        if ($editCount < $matchCount) {
            $this->printApplyCheckBox('be-applyall', $stats, 'ttl_applyall');
        } else {
            echo $stats;
        }

        echo '</div></div>';
    }

    /**
     *
     */
    public function printMatches($pages)
    {
        foreach ($pages as $page) {
            echo '<div class="be-file">';

            $this->printPageStats($page);
            $this->printPageActions($page->getId());
            $this->printPageMatches($page);

            echo '</div>';
        }
    }

    /**
     *
     */
    public function printMainForm($enableApply)
    {
        echo '<div id="be-mainform">';

        echo '<div>';

        echo '<div id="be-editboxes">';
        echo '<table>';

        $this->printFormEdit('lbl_ns', 'namespace');
        $this->printFormEdit('lbl_search', 'search');
        $this->printFormEdit('lbl_replace', 'replace');
        $this->printFormEdit('lbl_summary', 'summary');

        echo '</table>';
        echo '</div>';

        $this->printOptions();

        echo '</div>';

        // Value for this hidden input is set before submit through jQuery, containing
        // JSON-encoded list of all checked checkbox ids for single matches.
        // Consolidating these inputs into a single string variable avoids problems for
        // huge replacement sets exceeding `max_input_vars` in `php.ini`.
        echo '<input type="hidden" name="apply" value="" />';

        echo '<div id="be-submitbar">';

        $this->printSubmitButton('cmd[preview]', 'btn_preview');
        $this->printSubmitButton('cmd[apply]', 'btn_apply', $enableApply);

        echo '<div id="be-progressbar">';
        echo '<div id="be-progresswrap"><div id="be-progress"></div></div>';

        $this->printButton('cancel', 'btn_cancel');

        echo '</div>';
        echo '</div>';

        echo '</div>';
    }

    /**
     *
     */
    private function printJavascriptLang()
    {
        echo '<script type="text/javascript">';

        $langIds = ['hnt_textsearch', 'hnt_textreplace', 'hnt_regexpsearch', 'hnt_regexpreplace',
                'hnt_advregexpsearch', 'war_nosummary'];
        $lang = [];

        foreach ($langIds as $id) {
            $lang[$id] = $this->getLang($id);
        }

        echo 'var batcheditLang = ' . json_encode($lang) . ';';
        echo '</script>';
    }

    /**
     *
     */
    private function printApplyCheckBox($id, $label, $title, $checked = false)
    {
        $checked = $checked ? ' checked="checked"' : '';

        echo '<span class="be-apply" title="' . $this->getLang($title) . '">';
        echo '<input type="checkbox" id="' . $id . '"' . $checked . ' />';
        echo '<label for="' . $id . '">' . $label . '</label>';
        echo '</span>';
    }

    /**
     *
     */
    private function printPageStats($page)
    {
        $stats = $this->getLang(
            'sts_page',
            $page->getId(),
            $this->getLangPlural('sts_matches', count($page->getMatches()))
        );

        echo '<div class="be-stats">';

        if ($page->hasUnappliedMatches()) {
            $this->printApplyCheckBox($page->getId(), $stats, 'ttl_applyfile', !$page->hasUnmarkedMatches());
        } else {
            echo $stats;
        }

        echo '</div>';
    }

    /**
     *
     */
    private function printPageActions($pageId)
    {
        $link = wl($pageId);

        echo '<div class="be-actions">';

        $this->printAction($link, 'ttl_view', 'file-document');
        $this->printAction($link . (!str_contains($link, '?') ? '?' : '&') . 'do=edit', 'ttl_edit', 'pencil');
        $this->printAction('#be-mainform', 'ttl_mainform', 'arrow-down');

        echo '</div>';
    }

    /**
     *
     */
    private function printAction($href, $titleId, $iconId)
    {
        $action = '<a class="be-action" href="' . $href . '" title="' . $this->getLang($titleId) . '">';
        $action .= $this->getSvg($iconId);
        $action .= '</a>';

        echo $action;
    }

    /**
     *
     */
    private function printPageMatches($page)
    {
        foreach ($page->getMatches() as $match) {
            echo '<div class="be-match">';

            $this->printMatchHeader($page->getId(), $match);
            $this->printMatchTable($match);

            echo '</div>';
        }
    }

    /**
     *
     */
    private function printMatchHeader($pageId, $match)
    {
        $id = $pageId . '#' . $match->getPageOffset();

        echo '<div class="be-matchid">';

        if (!$match->isApplied()) {
            $this->printApplyCheckBox($id, $id, 'ttl_applymatch', $match->isMarked());
        } else {
            // Add hidden checked checkbox to ensure that marked status is not lost on
            // applied matches if application is performed in multiple rounds. This can
            // be the case when one apply command is timed out and user issues a second
            // one to apply the remaining matches.
            echo '<input type="checkbox" id="' . $id . '" checked="checked" style="display:none;" />';
            echo $id;
        }

        echo '</div>';
    }

    /**
     *
     */
    private function printMatchTable($match)
    {
        $original = $this->prepareText($match->getOriginalText(), $match->isApplied() ? ' be-replaced' : 'be-preview');
        $replaced = $this->prepareText($match->getReplacedText(), $match->isApplied() ? ' be-applied' : 'be-preview');
        $before = $this->prepareText($match->getContextBefore());
        $after = $this->prepareText($match->getContextAfter());

        echo '<table><tr>';
        echo '<td class="be-text">' . $before . $original . $after . '</td>';
        echo '<td class="be-arrow">' . $this->getSvg('slide-arrow-right') . '</td>';
        echo '<td class="be-text">' . $before . $replaced . $after . '</td>';
        echo '</tr></table>';
    }

    /**
     * Prepare wiki text to be displayed as html
     */
    private function prepareText($text, $highlight = '')
    {
        $html = htmlspecialchars($text);
        $html = str_replace("\n", '<br />', $html);

        if ($highlight != '') {
            return '<span class="' . $highlight . '">' . $html . '</span>';
        }

        return $html;
    }

    /**
     *
     */
    private function printFormEdit($title, $name)
    {
        echo '<tr>';
        echo '<td class="be-title">' . $this->getLang($title) . '</td>';
        echo '<td class="be-edit">';

        switch ($name) {
            case 'namespace':
                $this->printEditBox($name);
                break;

            case 'search':
            case 'replace':
                $multiline = isset($_REQUEST['multiline']);
                $placeholder = $this->getLang($this->getPlaceholderId($name));

                $this->printEditBox($name, false, true, !$multiline, $placeholder);
                $this->printTextArea($name, $multiline, $placeholder);
                break;

            case 'summary':
                $this->printEditBox($name);
                $this->printCheckBox('minor', 'lbl_minor');
                break;
        }

        echo '</td>';
        echo '</tr>';
    }

    /**
     *
     */
    private function getPlaceholderId($editName)
    {
        switch ($editName) {
            case 'search':
                switch ($_REQUEST['searchmode']) {
                    case 'text':
                        return 'hnt_textsearch';
                    case 'regexp':
                        return isset($_REQUEST['advregexp']) ? 'hnt_advregexpsearch' : 'hnt_regexpsearch';
                }
                break;
            case 'replace':
                return 'hnt_' . $_REQUEST['searchmode'] . 'replace';
        }

        return '';
    }

    /**
     *
     */
    private function printOptions()
    {
        $style = 'min-width: ' . $this->getLang('dim_options') . ';';

        echo '<div id="be-options" style="' . $style . '">';

        echo '<div class="be-radiogroup">';
        echo '<div>' . $this->getLang('lbl_searchmode') . '</div>';

        $this->printRadioButton('searchmode', 'text', 'lbl_searchtext');
        $this->printRadioButton('searchmode', 'regexp', 'lbl_searchregexp');

        echo '</div>';

        $this->printCheckBox('matchcase', 'lbl_matchcase');
        $this->printCheckBox('multiline', 'lbl_multiline');

        echo '</div>';

        echo '<div class="be-actions">';

        $this->printAction('javascript:openAdvancedOptions();', 'ttl_extoptions', 'settings');

        echo '</div>';

        $style = 'width: ' . $this->getLang('dim_extoptions') . ';';

        echo '<div id="be-extoptions" style="' . $style . '">';
        echo '<div class="be-actions">';

        $this->printAction('javascript:closeAdvancedOptions();', '', 'close');

        echo '</div>';

        $this->printCheckBox('advregexp', 'lbl_advregexp');
        $this->printCheckBox('matchctx', 'printMatchContextLabel');
        $this->printCheckBox('searchlimit', 'printSearchLimitLabel');
        $this->printCheckBox('keepmarks', 'printKeepMarksLabel');
        $this->printCheckBox('tplpatterns', 'lbl_tplpatterns');
        $this->printCheckBox('checksummary', 'lbl_checksummary');

        echo '</div>';
    }

    /**
     *
     */
    private function printMatchContextLabel()
    {
        $label = preg_split('/(\{\d\})/', $this->getLang('lbl_matchctx'), -1, PREG_SPLIT_DELIM_CAPTURE);
        $edits = ['{1}' => 'ctxchars', '{2}' => 'ctxlines'];

        $this->printLabel('matchctx', $label[0]);
        $this->printEditBox($edits[$label[1]], true, isset($_REQUEST['matchctx']));
        $this->printLabel('matchctx', $label[2]);
        $this->printEditBox($edits[$label[3]], true, isset($_REQUEST['matchctx']));
        $this->printLabel('matchctx', $label[4]);
    }

    /**
     *
     */
    private function printSearchLimitLabel()
    {
        $label = explode('{1}', $this->getLang('lbl_searchlimit'));

        $this->printLabel('searchlimit', $label[0]);
        $this->printEditBox('searchmax', true, isset($_REQUEST['searchlimit']));
        $this->printLabel('searchlimit', $label[1]);
    }

    /**
     *
     */
    private function printKeepMarksLabel()
    {
        $label = explode('{1}', $this->getLang('lbl_keepmarks'));
        $disabled = isset($_REQUEST['keepmarks']) ? '' : ' disabled="disabled"';

        $this->printLabel('keepmarks', $label[0]);

        echo '<select name="markpolicy"' . $disabled . '>';

        for ($i = 1; $i <= 4; $i++) {
            $selected = $_REQUEST['markpolicy'] == $i ? ' selected="selected"' : '';

            echo '<option value="' . $i . '"' . $selected . '>' . $this->getLang('lbl_keepmarks' . $i) . '</option>';
        }

        echo '</select>';

        $this->printLabel('keepmarks', $label[1]);
    }

    /**
     *
     */
    private function printEditBox($name, $submitted = true, $enabled = true, $visible = true, $placeholder = '')
    {
        $html = '<input type="text" class="be-edit" id="be-' . $name . 'edit"';

        if ($submitted) {
            $html .= ' name="' . $name . '"';
        }

        if (!empty($placeholder)) {
            $html .= ' placeholder="' . $placeholder . '"';
        }

        if (($submitted || $visible) && isset($_REQUEST[$name])) {
            $html .= ' value="' . htmlspecialchars($_REQUEST[$name]) . '"';
        }

        if (!$enabled) {
            $html .= ' disabled="disabled"';
        }

        if (!$visible) {
            $html .= ' style="display: none;"';
        }

        echo $html . ' />';
    }

    /**
     *
     */
    private function printTextArea($name, $visible = true, $placeholder = '')
    {
        $html = '<textarea class="be-edit" id="be-' . $name . 'area" name="' . $name . '"';

        if (!empty($placeholder)) {
            $html .= ' placeholder="' . $placeholder . '"';
        }

        $style = [];

        if (!$visible) {
            $style[] = 'display: none;';
        }

        $height = $this->config !== null ? (int)$this->config->getConf($name . 'height') : 0;
        if ($height > 0 && $height <= 2000) {
            $style[] = 'height: ' . $height . 'px;';
        }

        if ($style !== []) {
            $html .= ' style="' . implode(' ', $style) . '"';
        }

        $html .= '>';

        if (isset($_REQUEST[$name])) {
            $value = $_REQUEST[$name];

            // HACK: It seems that even with "white-space: pre" textarea trims one leading
            // empty line. To workaround this duplicate the empty line.
            if (preg_match("/^(\r?\n)/", $value, $match) == 1) {
                $value = $match[1] . $value;
            }

            $html .= htmlspecialchars($value);
        }

        echo $html . '</textarea>';
    }

    /**
     *
     */
    private function printCheckBox($name, $label)
    {
        $html = '<input type="checkbox" id="be-' . $name . '" name="' . $name . '" value="on"';

        if (isset($_REQUEST[$name])) {
            $html .= ' checked="checked"';
        }

        echo '<div class="be-checkbox">';
        echo $html . ' />';

        $this->printLabel($name, $label);

        echo '</div>';
    }

    /**
     *
     */
    private function printRadioButton($group, $name, $label)
    {
        $id = $group . $name;
        $html = '<input type="radio" id="be-' . $id . '" name="' . $group . '" value="' . $name . '"';

        if (isset($_REQUEST[$group]) && $_REQUEST[$group] == $name) {
            $html .= ' checked="checked"';
        }

        echo '<div class="be-radiobtn">';
        echo $html . ' />';

        $this->printLabel($id, $label);

        echo '</div>';
    }

    /**
     *
     */
    private function printLabel($name, $label)
    {
        if (str_starts_with($label, 'print')) {
            $this->$label();
        } else {
            if (str_starts_with($label, 'lbl_')) {
                $label = $this->getLang($label);
            } else {
                $label = trim($label);
            }

            if (!empty($label)) {
                echo '<label for="be-' . $name . '">' . $label . '</label>';
            }
        }
    }

    /**
     *
     */
    private function printSubmitButton($name, $label, $enabled = true)
    {
        $html = '<input type="submit" class="button be-button be-submit" name="' . $name
            . '" value="' . $this->getLang($label) . '"';

        if (!$enabled) {
            $html .= ' disabled="disabled"';
        }

        echo $html . ' />';
    }

    /**
     *
     */
    private function printButton($name, $label)
    {
        echo '<input type="button" class="button be-button" name="' . $name
            . '" value="' . $this->getLang($label) . '" />';
    }

    /**
     *
     */
    private function getLang($id)
    {
        $string = $this->plugin->getLang($id);

        if (func_num_args() > 1) {
            $search = [];
            $replace = [];

            for ($i = 1; $i < func_num_args(); $i++) {
                $search[$i - 1] = '{' . $i . '}';
                $replace[$i - 1] = func_get_arg($i);
            }

            $string = str_replace($search, $replace, $string);
        }

        return $string;
    }

    /**
     *
     */
    private function getLangPlural($id, $quantity)
    {
        $lang = $this->getLang($id . $this->getPluralForm($quantity), $quantity);

        if (!empty($lang)) {
            return $lang;
        }

        return $this->getLang($id . '#many', $quantity);
    }

    /**
     *
     */
    private function getPluralForm($quantity)
    {
        global $conf;

        if ($conf['lang'] == 'ru') {
            $quantity %= 100;

            if ($quantity >= 5 && $quantity <= 20) {
                return '#many';
            }

            $quantity %= 10;

            if ($quantity >= 2 && $quantity <= 4) {
                return '#few';
            }
        }

        if ($quantity == 1) {
            return '#one';
        }

        return '#many';
    }

    /**
     *
     */
    private function getSvg($id)
    {
        if (!array_key_exists($id, $this->svgCache)) {
            $this->svgCache[$id] = file_get_contents(DOKU_PLUGIN . 'batchedit/images/' . $id . '.svg');
        }

        return $this->svgCache[$id];
    }
}
