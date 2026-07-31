<?php

/**
 * @package     Zardoz.Plugin
 * @subpackage  System.ZardozWebmcp
 *
 * @copyright   (C) Zardoz. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Zardoz\Plugin\System\ZardozWebmcp\Extension;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Zardoz\Plugin\System\ZardozWebmcp\Helper\ContentHelper;
use Zardoz\Plugin\System\ZardozWebmcp\Helper\ToolConfigHelper;

\defined('_JEXEC') or die;

/**
 * Exposes Joomla site features to browser AI agents through the WebMCP APIs.
 *
 * Two mechanisms are used, both driven entirely by plugin parameters:
 *
 *  - Declarative API: `toolname` / `tooldescription` / `toolparamdescription`
 *    attributes are added to existing site forms.
 *  - Imperative API: read-only discovery tools are registered with
 *    `document.modelContext.registerTool()` and backed by com_ajax endpoints.
 *
 * @since  1.0.0
 */
final class ZardozWebmcp extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    /**
     * Load the plugin language files on instantiation.
     *
     * @var  boolean
     */
    protected $autoloadLanguage = true;

    /**
     * Cached "should this request be annotated" decision.
     *
     * @var  boolean|null
     */
    private ?bool $active = null;

    /**
     * Cached tool configuration passed to the browser.
     *
     * @var  array|null
     */
    private ?array $toolConfig = null;

    /**
     * Returns an array of events this subscriber will listen to.
     *
     * @return  array
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeCompileHead'  => 'injectAssets',
            'onAfterRender'        => 'annotateRenderedHtml',
            'onAjaxZardozwebmcp'   => 'handleAjax',
        ];
    }

    /* ---------------------------------------------------------------------
     * Front-end injection
     * ------------------------------------------------------------------ */

    /**
     * Injects the origin trial token, the tool configuration and the assets.
     *
     * @param   Event  $event  The onBeforeCompileHead event.
     *
     * @return  void
     */
    public function injectAssets(Event $event): void
    {
        if (!$this->isActive()) {
            return;
        }

        /** @var HtmlDocument $document */
        $document = $this->getApplication()->getDocument();

        // The origin trial token must be present before any WebMCP call is made.
        $token = trim((string) $this->params->get('origin_trial_token', ''));

        if ($token !== '') {
            // One meta tag per token. setMetaData() is keyed by name and would
            // keep only the last one, so the tags are added directly.
            foreach (preg_split('/\R+/', $token) as $line) {
                $line = trim($line);

                if ($line !== '') {
                    $document->addCustomTag(
                        '<meta http-equiv="origin-trial" content="'
                        . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '">'
                    );
                }
            }
        }

        $config = $this->getToolConfig();

        // Nothing enabled: do not ship any JavaScript at all.
        if (empty($config['tools']) && empty($config['forms'])) {
            return;
        }

        $method = (string) $this->params->get('injection_method', 'client');

        // With server-side annotation and no imperative tools there is nothing
        // left for the browser to do, so no assets are loaded at all.
        if ($method === 'server' && empty($config['tools'])) {
            return;
        }

        $document->addScriptOptions('plg_system_zardozwebmcp', $config);

        $wa = $document->getWebAssetManager();
        $wa->getRegistry()->addExtensionRegistryFile('plg_system_zardozwebmcp');
        $wa->useStyle('plg_system_zardozwebmcp.webmcp');
        $wa->useScript('plg_system_zardozwebmcp.webmcp');
    }

    /**
     * Server-side fallback that writes the declarative attributes straight into
     * the rendered HTML, for agents that read the DOM before scripts run.
     *
     * @param   Event  $event  The onAfterRender event.
     *
     * @return  void
     */
    public function annotateRenderedHtml(Event $event): void
    {
        $method = (string) $this->params->get('injection_method', 'client');

        if ($method === 'client' || !$this->isActive()) {
            return;
        }

        $config = $this->getToolConfig();

        if (empty($config['forms'])) {
            return;
        }

        $app  = $this->getApplication();
        $body = $app->getBody();

        if (stripos($body, '<form') === false) {
            return;
        }

        $app->setBody(ToolConfigHelper::annotateHtml($body, $config['forms']));
    }

    /* ---------------------------------------------------------------------
     * com_ajax endpoints backing the imperative tools
     * ------------------------------------------------------------------ */

    /**
     * Handles `index.php?option=com_ajax&group=system&plugin=zardozwebmcp&format=json`.
     *
     * @param   Event  $event  The com_ajax event.
     *
     * @return  void
     */
    public function handleAjax(Event $event): void
    {
        $result = $event->getArgument('result', []);
        $result = \is_array($result) ? $result : [];

        $result[] = $this->dispatchAjax();

        $event->setArgument('result', $result);
    }

    /**
     * Routes an AJAX request to the matching tool handler.
     *
     * @return  array
     */
    private function dispatchAjax(): array
    {
        $app = $this->getApplication();

        if (!$app instanceof SiteApplication || !(int) $this->params->get('enabled_site', 1)) {
            return ['error' => 'WebMCP tools are not enabled for this site.'];
        }

        // The "guests only" setting has to hold here too, not just when the
        // assets are injected, or a signed-in session could still call through.
        if ((int) $this->params->get('guest_only_public', 0) && !($app->getIdentity()?->guest ?? true)) {
            return ['error' => 'WebMCP tools are only available to signed-out visitors on this site.'];
        }

        if (!$this->checkRateLimit()) {
            return ['error' => 'Rate limit exceeded. Slow down and try again in a minute.'];
        }

        $input  = $app->getInput();
        $action = $input->getCmd('tool', '');

        try {
            $helper = new ContentHelper($this->getDatabase(), $app, $this->params);

            switch ($action) {
                case 'search':
                    if (!(int) $this->params->get('tool_search_enabled', 1)) {
                        return ['error' => 'The search tool is disabled.'];
                    }

                    return $helper->search(
                        $input->getString('query', ''),
                        $input->getInt('limit', (int) $this->params->get('tool_search_limit', 10))
                    );

                case 'articles':
                    if (!(int) $this->params->get('tool_articles_enabled', 1)) {
                        return ['error' => 'The article listing tool is disabled.'];
                    }

                    return $helper->listArticles(
                        $input->getString('category', ''),
                        $input->getInt('limit', (int) $this->params->get('tool_articles_limit', 10)),
                        $input->getCmd('order', (string) $this->params->get('tool_articles_ordering', 'latest'))
                    );

                case 'categories':
                    if (!(int) $this->params->get('tool_categories_enabled', 1)) {
                        return ['error' => 'The category listing tool is disabled.'];
                    }

                    return $helper->listCategories();

                default:
                    return ['error' => 'Unknown tool. Expected one of: search, articles, categories.'];
            }
        } catch (\Throwable $e) {
            if (JDEBUG) {
                return ['error' => 'Tool execution failed: ' . $e->getMessage()];
            }

            return ['error' => 'Tool execution failed.'];
        }
    }

    /**
     * Simple per-session sliding window rate limit for the AJAX endpoints.
     *
     * @return  boolean  True when the request is allowed.
     */
    private function checkRateLimit(): bool
    {
        $limit = (int) $this->params->get('rate_limit', 60);

        if ($limit <= 0) {
            return true;
        }

        $session = $this->getApplication()->getSession();
        $now     = time();
        $hits    = (array) $session->get('plg_system_zardozwebmcp.hits', []);

        $hits = array_values(array_filter($hits, static fn ($ts) => ($now - (int) $ts) < 60));

        if (\count($hits) >= $limit) {
            $session->set('plg_system_zardozwebmcp.hits', $hits);

            return false;
        }

        $hits[] = $now;
        $session->set('plg_system_zardozwebmcp.hits', $hits);

        return true;
    }

    /* ---------------------------------------------------------------------
     * Internals
     * ------------------------------------------------------------------ */

    /**
     * Determines whether WebMCP annotations belong on the current request.
     *
     * @return  boolean
     */
    private function isActive(): bool
    {
        if ($this->active !== null) {
            return $this->active;
        }

        $this->active = false;

        $app = $this->getApplication();

        if (!$app instanceof SiteApplication) {
            return false;
        }

        if (!(int) $this->params->get('enabled_site', 1)) {
            return false;
        }

        if (!$app->getDocument() instanceof HtmlDocument) {
            return false;
        }

        // Never annotate non-HTML responses or AJAX/raw output.
        if ($app->getInput()->getCmd('format', 'html') !== 'html') {
            return false;
        }

        if ($app->getInput()->getCmd('tmpl', '') === 'component') {
            return false;
        }

        // Only expose tools to guests when the administrator asked for that.
        if ((int) $this->params->get('guest_only_public', 0) && !($app->getIdentity()?->guest ?? true)) {
            return false;
        }

        if (!$this->matchesMenuAssignment($app)) {
            return false;
        }

        $this->active = true;

        return true;
    }

    /**
     * Applies the include/exclude menu item assignment.
     *
     * @param   CMSApplicationInterface  $app  The site application.
     *
     * @return  boolean
     */
    private function matchesMenuAssignment(CMSApplicationInterface $app): bool
    {
        $mode = (string) $this->params->get('menu_assignment', 'all');

        if ($mode === 'all') {
            return true;
        }

        $items  = array_map('intval', (array) $this->params->get('menu_items', []));
        $itemId = (int) $app->getInput()->getInt('Itemid', 0);

        if ($mode === 'include') {
            return \in_array($itemId, $items, true);
        }

        return !\in_array($itemId, $items, true);
    }

    /**
     * Builds (and caches) the configuration handed to the browser.
     *
     * @return  array
     */
    private function getToolConfig(): array
    {
        if ($this->toolConfig === null) {
            $this->toolConfig = ToolConfigHelper::build($this->params);
        }

        return $this->toolConfig;
    }
}
