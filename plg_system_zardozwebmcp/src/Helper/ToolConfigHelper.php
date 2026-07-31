<?php

/**
 * @package     Zardoz.Plugin
 * @subpackage  System.ZardozWebmcp
 *
 * @copyright   (C) Zardoz. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Zardoz\Plugin\System\ZardozWebmcp\Helper;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

\defined('_JEXEC') or die;

/**
 * Turns plugin parameters into the configuration the browser-side modules use.
 *
 * Everything an agent sees - tool names, descriptions, schemas, which forms are
 * annotated - originates here, and every value is administrator configurable.
 *
 * @since  1.0.0
 */
abstract class ToolConfigHelper
{
    /**
     * Builds the full client configuration.
     *
     * @param   Registry  $params  The plugin parameters.
     *
     * @return  array
     */
    public static function build(Registry $params): array
    {
        return [
            'endpoint'    => Uri::root(true) . '/index.php?option=com_ajax&group=system&plugin=zardozwebmcp&format=json',
            'method'      => (string) $params->get('injection_method', 'client'),
            'debug'       => (bool) $params->get('debug', 0),
            'annotations' => [
                'untrustedContentHint' => (bool) $params->get('untrusted_content_hint', 1),
            ],
            'tools'       => self::buildTools($params),
            'forms'       => self::buildForms($params),
        ];
    }

    /**
     * Builds the imperative tool definitions.
     *
     * @param   Registry  $params  The plugin parameters.
     *
     * @return  array
     */
    private static function buildTools(Registry $params): array
    {
        $tools = [];

        if ((int) $params->get('tool_search_enabled', 1)) {
            $limit = self::clamp((int) $params->get('tool_search_limit', 10), 1, 50);

            $tools[] = [
                'id'          => 'search',
                'kind'        => 'ajax',
                'name'        => self::toolName($params, 'tool_search_name', 'search_site'),
                'description' => self::describe($params, 'tool_search_description', 'PLG_ZARDOZWEBMCP_DEFAULT_DESC_SEARCH'),
                'readOnly'    => true,
                'defaults'    => ['limit' => $limit],
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'query' => [
                            'type'        => 'string',
                            'description' => Text::_('PLG_ZARDOZWEBMCP_SCHEMA_QUERY'),
                            'minLength'   => 2,
                        ],
                        'limit' => [
                            'type'        => 'integer',
                            'description' => Text::_('PLG_ZARDOZWEBMCP_SCHEMA_LIMIT'),
                            'minimum'     => 1,
                            'maximum'     => $limit,
                        ],
                    ],
                    'required'   => ['query'],
                ],
            ];
        }

        if ((int) $params->get('tool_articles_enabled', 1)) {
            $limit = self::clamp((int) $params->get('tool_articles_limit', 10), 1, 50);

            $tools[] = [
                'id'          => 'articles',
                'kind'        => 'ajax',
                'name'        => self::toolName($params, 'tool_articles_name', 'list_articles'),
                'description' => self::describe($params, 'tool_articles_description', 'PLG_ZARDOZWEBMCP_DEFAULT_DESC_ARTICLES'),
                'readOnly'    => true,
                'defaults'    => [
                    'limit' => $limit,
                    'order' => (string) $params->get('tool_articles_ordering', 'latest'),
                ],
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'category' => [
                            'type'        => 'string',
                            'description' => Text::_('PLG_ZARDOZWEBMCP_SCHEMA_CATEGORY'),
                        ],
                        'limit'    => [
                            'type'        => 'integer',
                            'description' => Text::_('PLG_ZARDOZWEBMCP_SCHEMA_LIMIT'),
                            'minimum'     => 1,
                            'maximum'     => $limit,
                        ],
                        'order'    => [
                            'type'        => 'string',
                            'description' => Text::_('PLG_ZARDOZWEBMCP_SCHEMA_ORDER'),
                            'enum'        => ['latest', 'oldest', 'alpha', 'hits'],
                        ],
                    ],
                ],
            ];
        }

        if ((int) $params->get('tool_categories_enabled', 1)) {
            $tools[] = [
                'id'          => 'categories',
                'kind'        => 'ajax',
                'name'        => self::toolName($params, 'tool_categories_name', 'list_categories'),
                'description' => self::describe($params, 'tool_categories_description', 'PLG_ZARDOZWEBMCP_DEFAULT_DESC_CATEGORIES'),
                'readOnly'    => true,
                'defaults'    => [],
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => new \stdClass(),
                ],
            ];
        }

        if ((int) $params->get('tool_navigate_enabled', 1)) {
            $tools[] = [
                'id'          => 'navigate',
                'kind'        => 'client',
                'name'        => self::toolName($params, 'tool_navigate_name', 'navigate_to'),
                'description' => self::describe($params, 'tool_navigate_description', 'PLG_ZARDOZWEBMCP_DEFAULT_DESC_NAVIGATE'),
                'readOnly'    => false,
                'defaults'    => [],
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'url' => [
                            'type'        => 'string',
                            'description' => Text::_('PLG_ZARDOZWEBMCP_SCHEMA_URL'),
                        ],
                    ],
                    'required'   => ['url'],
                ],
            ];
        }

        if ((int) $params->get('tool_context_enabled', 1)) {
            $tools[] = [
                'id'          => 'context',
                'kind'        => 'client',
                'name'        => self::toolName($params, 'tool_context_name', 'get_page_context'),
                'description' => self::describe($params, 'tool_context_description', 'PLG_ZARDOZWEBMCP_DEFAULT_DESC_CONTEXT'),
                'readOnly'    => true,
                'defaults'    => [],
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => new \stdClass(),
                ],
            ];
        }

        return $tools;
    }

    /**
     * Builds the declarative form annotation definitions.
     *
     * @param   Registry  $params  The plugin parameters.
     *
     * @return  array
     */
    private static function buildForms(Registry $params): array
    {
        $forms = [];

        if ((int) $params->get('form_contact_enabled', 1)) {
            $forms[] = [
                'selector'        => (string) $params->get('form_contact_selector', 'form#contact-form'),
                'toolname'        => self::toolName($params, 'form_contact_name', 'send_contact_message'),
                'tooldescription' => self::describe($params, 'form_contact_description', 'PLG_ZARDOZWEBMCP_DEFAULT_DESC_CONTACT'),
                'autosubmit'      => (bool) $params->get('form_contact_autosubmit', 0),
                'params'          => [
                    ['field' => 'jform[contact_name]', 'description' => Text::_('PLG_ZARDOZWEBMCP_CONTACT_PARAM_NAME')],
                    ['field' => 'jform[contact_email]', 'description' => Text::_('PLG_ZARDOZWEBMCP_CONTACT_PARAM_EMAIL')],
                    ['field' => 'jform[contact_subject]', 'description' => Text::_('PLG_ZARDOZWEBMCP_CONTACT_PARAM_SUBJECT')],
                    ['field' => 'jform[contact_message]', 'description' => Text::_('PLG_ZARDOZWEBMCP_CONTACT_PARAM_MESSAGE')],
                ],
            ];
        }

        if ((int) $params->get('form_login_enabled', 0)) {
            $forms[] = [
                'selector'        => (string) $params->get('form_login_selector', 'form#login-form, form.mod-login'),
                'toolname'        => self::toolName($params, 'form_login_name', 'fill_login_form'),
                'tooldescription' => self::describe($params, 'form_login_description', 'PLG_ZARDOZWEBMCP_DEFAULT_DESC_LOGIN'),

                // Credentials are never submitted without a deliberate human click.
                'autosubmit'      => false,
                'params'          => [
                    ['field' => 'username', 'description' => Text::_('PLG_ZARDOZWEBMCP_LOGIN_PARAM_USERNAME')],
                    ['field' => 'password', 'description' => Text::_('PLG_ZARDOZWEBMCP_LOGIN_PARAM_PASSWORD')],
                ],
            ];
        }

        foreach ((array) $params->get('custom_forms', []) as $row) {
            $row = (array) $row;

            $selector = trim((string) ($row['selector'] ?? ''));
            $name     = self::sanitiseName((string) ($row['toolname'] ?? ''));

            if ($selector === '' || $name === '') {
                continue;
            }

            $rowParams = [];

            foreach ((array) ($row['params'] ?? []) as $param) {
                $param = (array) $param;
                $field = trim((string) ($param['field'] ?? ''));

                if ($field === '') {
                    continue;
                }

                $rowParams[] = [
                    'field'       => $field,
                    'description' => (string) ($param['description'] ?? ''),
                ];
            }

            $forms[] = [
                'selector'        => $selector,
                'toolname'        => $name,
                'tooldescription' => (string) ($row['tooldescription'] ?? ''),
                'autosubmit'      => (bool) ($row['autosubmit'] ?? 0),
                'params'          => $rowParams,
            ];
        }

        return $forms;
    }

    /* ---------------------------------------------------------------------
     * Server-side declarative annotation
     * ------------------------------------------------------------------ */

    /**
     * Writes the declarative attributes into rendered HTML.
     *
     * Only simple `#id`, `.class` and `tag#id` / `tag.class` selectors (optionally
     * comma separated) are supported here, and the matching is done with a regular
     * expression rather than a real HTML parser. Anything more complex - or any
     * markup with a stray `>` inside an attribute value - needs the client-side
     * injection method.
     *
     * @param   string  $html   The rendered document body.
     * @param   array   $forms  The form definitions.
     *
     * @return  string
     */
    public static function annotateHtml(string $html, array $forms): string
    {
        $definitions = [];

        foreach ($forms as $form) {
            $matchers = self::parseSelector((string) $form['selector']);

            if ($matchers !== []) {
                $definitions[] = ['form' => $form, 'matchers' => $matchers];
            }
        }

        if ($definitions === []) {
            return $html;
        }

        // Forms cannot nest, so a non-greedy match safely isolates each one and
        // keeps the field annotations scoped to the form they belong to.
        $result = preg_replace_callback(
            '#<form\b([^>]*)>(.*?)</form\s*>#is',
            static function (array $match) use ($definitions): string {
                $attributes = $match[1];
                $body       = $match[2];

                // Do not annotate the same form twice.
                if (stripos($attributes, 'toolname=') !== false) {
                    return $match[0];
                }

                foreach ($definitions as $definition) {
                    if (!self::attributesMatch($attributes, $definition['matchers'])) {
                        continue;
                    }

                    $form = $definition['form'];

                    $extra = ' toolname="' . htmlspecialchars((string) $form['toolname'], ENT_QUOTES, 'UTF-8') . '"'
                        . ' tooldescription="' . htmlspecialchars((string) $form['tooldescription'], ENT_QUOTES, 'UTF-8') . '"';

                    if (!empty($form['autosubmit'])) {
                        $extra .= ' toolautosubmit';
                    }

                    return '<form' . $attributes . $extra . '>'
                        . self::annotateFields($body, (array) ($form['params'] ?? []))
                        . '</form>';
                }

                return $match[0];
            },
            $html
        );

        return $result ?? $html;
    }

    /**
     * Adds `toolparamdescription` to the named fields inside one form.
     *
     * @param   string  $body    The inner HTML of the form.
     * @param   array   $params  The configured field descriptions.
     *
     * @return  string
     */
    private static function annotateFields(string $body, array $params): string
    {
        foreach ($params as $param) {
            $field       = (string) ($param['field'] ?? '');
            $description = (string) ($param['description'] ?? '');

            if ($field === '' || $description === '') {
                continue;
            }

            $pattern = '#<(input|select|textarea)\b([^>]*\bname\s*=\s*(["\'])'
                . preg_quote($field, '#') . '\3[^>]*)>#i';

            $body = preg_replace_callback(
                $pattern,
                static function (array $match) use ($description): string {
                    if (stripos($match[2], 'toolparamdescription=') !== false) {
                        return $match[0];
                    }

                    // Keep XHTML style self-closing tags valid.
                    $attributes = rtrim($match[2]);
                    $close      = str_ends_with($attributes, '/') ? ' />' : '>';
                    $attributes = rtrim(rtrim($attributes, '/'));

                    return '<' . $match[1] . $attributes
                        . ' toolparamdescription="' . htmlspecialchars($description, ENT_QUOTES, 'UTF-8') . '"'
                        . $close;
                },
                $body,
                1
            ) ?? $body;
        }

        return $body;
    }

    /**
     * Splits a selector list into id/class matchers.
     *
     * @param   string  $selector  The CSS selector list.
     *
     * @return  array
     */
    private static function parseSelector(string $selector): array
    {
        $matchers = [];

        foreach (explode(',', $selector) as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            if (preg_match('/^(?:form)?#([A-Za-z0-9_\-]+)$/', $part, $m)) {
                $matchers[] = ['type' => 'id', 'value' => $m[1]];
            } elseif (preg_match('/^(?:form)?\.([A-Za-z0-9_\-]+)$/', $part, $m)) {
                $matchers[] = ['type' => 'class', 'value' => $m[1]];
            }
        }

        return $matchers;
    }

    /**
     * Tests a raw attribute string against the parsed matchers.
     *
     * @param   string  $attributes  The raw attributes of a form tag.
     * @param   array   $matchers    The parsed matchers.
     *
     * @return  boolean
     */
    private static function attributesMatch(string $attributes, array $matchers): bool
    {
        preg_match('/\bid\s*=\s*"([^"]*)"|\bid\s*=\s*\'([^\']*)\'/i', $attributes, $idMatch);
        $id = trim(($idMatch[1] ?? '') . ($idMatch[2] ?? ''));

        preg_match('/\bclass\s*=\s*"([^"]*)"|\bclass\s*=\s*\'([^\']*)\'/i', $attributes, $classMatch);
        $classes = preg_split('/\s+/', trim(($classMatch[1] ?? '') . ($classMatch[2] ?? ''))) ?: [];

        foreach ($matchers as $matcher) {
            if ($matcher['type'] === 'id' && $id === $matcher['value']) {
                return true;
            }

            if ($matcher['type'] === 'class' && \in_array($matcher['value'], $classes, true)) {
                return true;
            }
        }

        return false;
    }

    /* ---------------------------------------------------------------------
     * Small helpers
     * ------------------------------------------------------------------ */

    /**
     * Reads a configured tool name, falling back to the shipped default.
     *
     * @param   Registry  $params    The plugin parameters.
     * @param   string    $key       The parameter name.
     * @param   string    $fallback  The default tool name.
     *
     * @return  string
     */
    private static function toolName(Registry $params, string $key, string $fallback): string
    {
        $name = self::sanitiseName((string) $params->get($key, ''));

        return $name !== '' ? $name : $fallback;
    }

    /**
     * Reads a configured description, falling back to the translated default.
     *
     * @param   Registry  $params  The plugin parameters.
     * @param   string    $key     The parameter name.
     * @param   string    $langKey The language key holding the default.
     *
     * @return  string
     */
    private static function describe(Registry $params, string $key, string $langKey): string
    {
        $value = trim((string) $params->get($key, ''));

        return $value !== '' ? $value : Text::_($langKey);
    }

    /**
     * Restricts a tool name to characters agents and JSON Schema handle well.
     *
     * @param   string  $name  The raw name.
     *
     * @return  string
     */
    private static function sanitiseName(string $name): string
    {
        return trim(preg_replace('/[^A-Za-z0-9_]/', '', $name) ?? '');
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
    private static function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
