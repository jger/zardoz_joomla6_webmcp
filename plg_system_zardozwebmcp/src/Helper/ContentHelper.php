<?php

/**
 * @package     Zardoz.Plugin
 * @subpackage  System.ZardozWebmcp
 *
 * @copyright   (C) Zardoz. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Zardoz\Plugin\System\ZardozWebmcp\Helper;

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Read-only content queries backing the imperative WebMCP tools.
 *
 * Every query is filtered by the view access levels of the *current* session,
 * so an agent can never reach content the human user could not reach by
 * browsing the site themselves.
 *
 * @since  1.0.0
 */
final class ContentHelper
{
    private DatabaseInterface $db;
    private SiteApplication $app;
    private Registry $params;

    /**
     * Constructor.
     *
     * @param   DatabaseInterface  $db      The database driver.
     * @param   SiteApplication    $app     The site application.
     * @param   Registry           $params  The plugin parameters.
     */
    public function __construct(DatabaseInterface $db, SiteApplication $app, Registry $params)
    {
        $this->db     = $db;
        $this->app    = $app;
        $this->params = $params;
    }

    /* ---------------------------------------------------------------------
     * Tools
     * ------------------------------------------------------------------ */

    /**
     * Full text search across the site.
     *
     * @param   string   $query  The search terms.
     * @param   integer  $limit  Maximum number of results.
     *
     * @return  array
     */
    public function search(string $query, int $limit): array
    {
        $query = trim($query);

        if (mb_strlen($query) < 2) {
            return ['error' => 'The "query" parameter must contain at least two characters.'];
        }

        $limit   = $this->clamp($limit, 1, (int) $this->params->get('tool_search_limit', 10));
        $backend = (string) $this->params->get('tool_search_backend', 'auto');

        if ($backend === 'auto') {
            $backend = $this->finderAvailable() ? 'finder' : 'content';
        }

        $results = $backend === 'finder'
            ? $this->searchFinder($query, $limit)
            : $this->searchContent($query, $limit);

        return [
            'query'   => $query,
            'backend' => $backend,
            'count'   => \count($results),
            'results' => $results,
        ];
    }

    /**
     * Lists published articles, optionally restricted to one category.
     *
     * @param   string   $category  Category title, alias or id. Empty for all.
     * @param   integer  $limit     Maximum number of results.
     * @param   string   $order     One of latest, oldest, alpha, hits.
     *
     * @return  array
     */
    public function listArticles(string $category, int $limit, string $order): array
    {
        $limit = $this->clamp($limit, 1, (int) $this->params->get('tool_articles_limit', 10));
        $db    = $this->db;

        // Anything unrecognised becomes "latest", and the agent is told so in
        // the response rather than being echoed a value that was not applied.
        $order = \in_array($order, ['latest', 'oldest', 'alpha', 'hits'], true) ? $order : 'latest';

        $ordering = match ($order) {
            'oldest' => $db->quoteName('a.publish_up') . ' ASC',
            'alpha'  => $db->quoteName('a.title') . ' ASC',
            'hits'   => $db->quoteName('a.hits') . ' DESC',
            default  => $db->quoteName('a.publish_up') . ' DESC',
        };

        $q = $db->getQuery(true)
            ->select(
                $db->quoteName(
                    ['a.id', 'a.title', 'a.alias', 'a.introtext', 'a.catid', 'a.language', 'a.publish_up', 'a.hits']
                )
            )
            ->select($db->quoteName('c.title', 'category_title'))
            ->from($db->quoteName('#__content', 'a'))
            ->join('INNER', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
            ->where($db->quoteName('a.state') . ' = 1')
            ->where($db->quoteName('c.published') . ' = 1')
            ->order($ordering);

        $this->applyAccess($q, 'a.access');
        $this->applyAccess($q, 'c.access');
        $this->applyLanguage($q, 'a.language');
        $this->applyPublishWindow($q, 'a');

        if ($category !== '') {
            $catId = $this->resolveCategory($category);

            if ($catId === null) {
                return ['error' => 'No published category matched that name. Call the category listing tool to see the available categories.'];
            }

            $q->where($db->quoteName('a.catid') . ' = :catid')
                ->bind(':catid', $catId, \Joomla\Database\ParameterType::INTEGER);
        }

        $q->setLimit($limit);

        $rows = $db->setQuery($q)->loadObjectList() ?: [];

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'title'     => $row->title,
                'url'       => $this->articleUrl($row),
                'category'  => $row->category_title,
                'published' => $row->publish_up,
                'excerpt'   => (int) $this->params->get('tool_articles_intro', 1) ? $this->excerpt($row->introtext) : null,
            ];
        }

        return [
            'count'    => \count($results),
            'order'    => $order,
            'category' => $category !== '' ? $category : null,
            'results'  => $results,
        ];
    }

    /**
     * Lists the published content categories visible to the current user.
     *
     * @return  array
     */
    public function listCategories(): array
    {
        $db  = $this->db;
        $now = Factory::getDate()->toSql();

        // The article count has to be filtered inside the ON clause, not the
        // WHERE clause, so that empty categories still appear - and so that the
        // count never reveals articles the visitor may not see.
        $levels = $this->viewLevels();

        $on = $db->quoteName('a.catid') . ' = ' . $db->quoteName('c.id')
            . ' AND ' . $db->quoteName('a.state') . ' = 1'
            . ' AND ' . $db->quoteName('a.access') . ' IN (' . implode(',', $levels) . ')'
            . ' AND (' . $db->quoteName('a.publish_up') . ' IS NULL OR '
            . $db->quoteName('a.publish_up') . ' <= ' . $db->quote($now) . ')'
            . ' AND (' . $db->quoteName('a.publish_down') . ' IS NULL OR '
            . $db->quoteName('a.publish_down') . ' >= ' . $db->quote($now) . ')';

        if ($this->app->getLanguageFilter()) {
            $tag = $this->app->getLanguage()->getTag();
            $on .= ' AND ' . $db->quoteName('a.language')
                . ' IN (' . $db->quote($tag) . ', ' . $db->quote('*') . ')';
        }

        $q = $db->getQuery(true)
            ->select($db->quoteName(['c.id', 'c.title', 'c.alias', 'c.description', 'c.level', 'c.language']))
            ->select('COUNT(' . $db->quoteName('a.id') . ') AS ' . $db->quoteName('article_count'))
            ->from($db->quoteName('#__categories', 'c'))
            ->join('LEFT', $db->quoteName('#__content', 'a'), $on)
            ->where($db->quoteName('c.extension') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('c.published') . ' = 1')

            // Grouping by the primary key is enough: every other selected column
            // is functionally dependent on it under ONLY_FULL_GROUP_BY.
            ->group($db->quoteName('c.id'))
            ->order($db->quoteName('c.lft') . ' ASC');

        $this->applyAccess($q, 'c.access');
        $this->applyLanguage($q, 'c.language');

        $q->setLimit(100);

        $rows = $db->setQuery($q)->loadObjectList() ?: [];

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'title'    => $row->title,
                'url'      => $this->absolute(RouteHelper::getCategoryRoute((int) $row->id, $row->language, 'com_content')),
                'articles' => (int) $row->article_count,
                'depth'    => (int) $row->level,
                'summary'  => $this->excerpt($row->description),
            ];
        }

        return [
            'count'   => \count($results),
            'results' => $results,
        ];
    }

    /* ---------------------------------------------------------------------
     * Search backends
     * ------------------------------------------------------------------ */

    /**
     * Searches the Smart Search index.
     *
     * @param   string   $query  The search terms.
     * @param   integer  $limit  Maximum number of results.
     *
     * @return  array
     */
    private function searchFinder(string $query, int $limit): array
    {
        $db     = $this->db;
        $search = '%' . str_replace(['%', '_'], ['\%', '\_'], $query) . '%';

        $q = $db->getQuery(true)
            ->select($db->quoteName(['l.title', 'l.description', 'l.route', 'l.url']))
            ->from($db->quoteName('#__finder_links', 'l'))
            ->where($db->quoteName('l.published') . ' = 1')
            ->where('(' . $db->quoteName('l.title') . ' LIKE :s1 OR ' . $db->quoteName('l.description') . ' LIKE :s2)')
            ->order($db->quoteName('l.start_date') . ' DESC');

        $q->bind(':s1', $search)->bind(':s2', $search);

        $this->applyAccess($q, 'l.access');
        $this->applyLanguage($q, 'l.language');

        $q->setLimit($limit);

        $rows = $db->setQuery($q)->loadObjectList() ?: [];

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'title'   => $row->title,
                'url'     => $this->absolute($row->route ?: $row->url),
                'excerpt' => $this->excerpt($row->description),
            ];
        }

        return $results;
    }

    /**
     * Fallback search over com_content when Smart Search is unavailable.
     *
     * @param   string   $query  The search terms.
     * @param   integer  $limit  Maximum number of results.
     *
     * @return  array
     */
    private function searchContent(string $query, int $limit): array
    {
        $db     = $this->db;
        $search = '%' . str_replace(['%', '_'], ['\%', '\_'], $query) . '%';

        $q = $db->getQuery(true)
            ->select($db->quoteName(['a.id', 'a.title', 'a.alias', 'a.introtext', 'a.catid', 'a.language']))
            ->from($db->quoteName('#__content', 'a'))
            ->join('INNER', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
            ->where($db->quoteName('a.state') . ' = 1')
            ->where($db->quoteName('c.published') . ' = 1')
            ->where(
                '(' . $db->quoteName('a.title') . ' LIKE :s1'
                . ' OR ' . $db->quoteName('a.introtext') . ' LIKE :s2'
                . ' OR ' . $db->quoteName('a.fulltext') . ' LIKE :s3)'
            )
            ->order($db->quoteName('a.publish_up') . ' DESC');

        $q->bind(':s1', $search)->bind(':s2', $search)->bind(':s3', $search);

        $this->applyAccess($q, 'a.access');
        $this->applyAccess($q, 'c.access');
        $this->applyLanguage($q, 'a.language');
        $this->applyPublishWindow($q, 'a');

        $q->setLimit($limit);

        $rows = $db->setQuery($q)->loadObjectList() ?: [];

        $results = [];

        foreach ($rows as $row) {
            $results[] = [
                'title'   => $row->title,
                'url'     => $this->articleUrl($row),
                'excerpt' => $this->excerpt($row->introtext),
            ];
        }

        return $results;
    }

    /**
     * Checks whether Smart Search is installed, enabled and populated.
     *
     * @return  boolean
     */
    private function finderAvailable(): bool
    {
        if (!ComponentHelper::isEnabled('com_finder')) {
            return false;
        }

        try {
            $tables = $this->db->getTableList();
            $prefix = $this->db->getPrefix();

            if (!\in_array($prefix . 'finder_links', $tables, true)) {
                return false;
            }

            $q = $this->db->getQuery(true)
                ->select('COUNT(*)')
                ->from($this->db->quoteName('#__finder_links'))
                ->where($this->db->quoteName('published') . ' = 1');

            return (int) $this->db->setQuery($q)->loadResult() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /* ---------------------------------------------------------------------
     * Query fragments
     * ------------------------------------------------------------------ */

    /**
     * Restricts a query to the view levels of the current session.
     *
     * @param   object  $q       The query.
     * @param   string  $column  The access column.
     *
     * @return  void
     */
    private function applyAccess($q, string $column): void
    {
        $q->whereIn($this->db->quoteName($column), $this->viewLevels());
    }

    /**
     * The view access levels of the current session.
     *
     * @return  array  A non-empty list of integer level ids.
     */
    private function viewLevels(): array
    {
        $identity = $this->app->getIdentity();
        $levels   = $identity ? $identity->getAuthorisedViewLevels() : [];

        return array_map('intval', $levels ?: [1]);
    }

    /**
     * Applies the language filter on multilingual sites.
     *
     * @param   object  $q       The query.
     * @param   string  $column  The language column.
     *
     * @return  void
     */
    private function applyLanguage($q, string $column): void
    {
        if (!$this->app->getLanguageFilter()) {
            return;
        }

        $tag = $this->app->getLanguage()->getTag();

        $q->whereIn($this->db->quoteName($column), [$tag, '*'], \Joomla\Database\ParameterType::STRING);
    }

    /**
     * Excludes content outside its publish window.
     *
     * @param   object  $q      The query.
     * @param   string  $alias  The table alias.
     *
     * @return  void
     */
    private function applyPublishWindow($q, string $alias): void
    {
        $now = Factory::getDate()->toSql();

        $q->where(
            '(' . $this->db->quoteName($alias . '.publish_up') . ' IS NULL OR '
            . $this->db->quoteName($alias . '.publish_up') . ' <= ' . $this->db->quote($now) . ')'
        );
        $q->where(
            '(' . $this->db->quoteName($alias . '.publish_down') . ' IS NULL OR '
            . $this->db->quoteName($alias . '.publish_down') . ' >= ' . $this->db->quote($now) . ')'
        );
    }

    /* ---------------------------------------------------------------------
     * Utilities
     * ------------------------------------------------------------------ */

    /**
     * Resolves a category id, alias or title to an id.
     *
     * @param   string  $category  The user supplied category reference.
     *
     * @return  integer|null
     */
    private function resolveCategory(string $category): ?int
    {
        $db = $this->db;

        // A numeric id goes through the same published/access checks as a title
        // or alias, so an invalid id reports "not found" rather than "no results".
        $id = ctype_digit($category) ? (int) $category : 0;

        $q = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('published') . ' = 1')
            ->where(
                '(' . $db->quoteName('id') . ' = :id'
                . ' OR ' . $db->quoteName('alias') . ' = :alias'
                . ' OR ' . $db->quoteName('title') . ' = :title)'
            )
            ->bind(':id', $id, \Joomla\Database\ParameterType::INTEGER)
            ->bind(':alias', $category)
            ->bind(':title', $category);

        $this->applyAccess($q, 'access');

        $q->setLimit(1);

        $id = $db->setQuery($q)->loadResult();

        return $id ? (int) $id : null;
    }

    /**
     * Builds an absolute, SEF article URL.
     *
     * @param   object  $row  An article row.
     *
     * @return  string
     */
    private function articleUrl(object $row): string
    {
        $link = RouteHelper::getArticleRoute(
            $row->id . ':' . $row->alias,
            (int) $row->catid,
            $row->language ?? '*'
        );

        return $this->absolute($link);
    }

    /**
     * Routes an internal link and makes it absolute.
     *
     * @param   string  $link  An internal Joomla link.
     *
     * @return  string
     */
    private function absolute(string $link): string
    {
        if ($link === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $link)) {
            return $link;
        }

        return Route::link('site', $link, false, Route::TLS_IGNORE, true);
    }

    /**
     * Produces a short plain-text excerpt for an agent to read.
     *
     * @param   string|null  $text  The raw HTML text.
     *
     * @return  string|null
     */
    private function excerpt(?string $text): ?string
    {
        $length = (int) $this->params->get('excerpt_length', 300);

        if ($length <= 0 || $text === null || $text === '') {
            return null;
        }

        if ((int) $this->params->get('strip_html', 1)) {
            $text = strip_tags($text);
        }

        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES, 'UTF-8')) ?? '');

        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) > $length) {
            $text = mb_substr($text, 0, $length) . '...';
        }

        return $text;
    }

    /**
     * Clamps an integer into a range.
     *
     * @param   integer  $value  The value.
     * @param   integer  $min    Lower bound.
     * @param   integer  $max    Upper bound.
     *
     * @return  integer
     */
    private function clamp(int $value, int $min, int $max): int
    {
        return max($min, min(max($min, $max), max($min, $value)));
    }
}
