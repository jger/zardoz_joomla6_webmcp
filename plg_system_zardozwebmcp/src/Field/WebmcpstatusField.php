<?php

/**
 * @package     Zardoz.Plugin
 * @subpackage  System.ZardozWebmcp
 *
 * @copyright   (C) Zardoz. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Zardoz\Plugin\System\ZardozWebmcp\Field;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Uri\Uri;

\defined('_JEXEC') or die;

/**
 * Read-only field that reports whether the site meets the WebMCP requirements.
 *
 * It renders in the plugin's "About" tab so an administrator can see, without
 * leaving the page, what still needs doing before agents can use the tools.
 *
 * @since  1.0.0
 */
final class WebmcpstatusField extends FormField
{
    /**
     * The form field type.
     *
     * @var  string
     */
    protected $type = 'Webmcpstatus';

    /**
     * Renders the status list.
     *
     * @return  string
     */
    protected function getInput(): string
    {
        $checks = array_merge(
            $this->environmentChecks(),
            $this->configurationChecks()
        );

        $html = '<ul class="list-group" id="' . $this->id . '">';

        foreach ($checks as $check) {
            $class = match ($check['level']) {
                'ok'    => 'success',
                'warn'  => 'warning',
                default => 'danger',
            };

            $badge = match ($check['level']) {
                'ok'    => Text::_('PLG_ZARDOZWEBMCP_STATUS_OK'),
                'warn'  => Text::_('PLG_ZARDOZWEBMCP_STATUS_WARN'),
                default => Text::_('PLG_ZARDOZWEBMCP_STATUS_FAIL'),
            };

            // The detail text comes from the plugin's own language file and is
            // deliberately rendered as HTML so it can contain <code> and links.
            // It never contains user input.
            $html .= '<li class="list-group-item d-flex justify-content-between align-items-start gap-3">'
                . '<div><strong>' . htmlspecialchars($check['title'], ENT_QUOTES, 'UTF-8') . '</strong>'
                . '<div class="small text-muted">' . $check['detail'] . '</div></div>'
                . '<span class="badge bg-' . $class . '">' . $badge . '</span>'
                . '</li>';
        }

        $html .= '</ul>';

        return $html;
    }

    /**
     * Checks that depend on the server and Joomla installation.
     *
     * @return  array
     */
    private function environmentChecks(): array
    {
        $checks = [];

        // The scheme of the *site* root, not of the current administrator request.
        $secure = strtolower((string) Uri::getInstance(Uri::root())->getScheme()) === 'https'
            || (int) Factory::getApplication()->get('force_ssl', 0) === 2;

        $checks[] = [
            'title'  => Text::_('PLG_ZARDOZWEBMCP_CHECK_HTTPS'),
            'detail' => Text::_('PLG_ZARDOZWEBMCP_CHECK_HTTPS_DETAIL'),
            'level'  => $secure ? 'ok' : 'fail',
        ];

        // The Origin-Agent-Cluster header is sent on the front end, which cannot
        // be inspected from here, so this is reported as something to verify.
        $checks[] = [
            'title'  => Text::_('PLG_ZARDOZWEBMCP_CHECK_ORIGIN_ISOLATION'),
            'detail' => Text::_('PLG_ZARDOZWEBMCP_CHECK_ORIGIN_ISOLATION_DETAIL'),
            'level'  => 'warn',
        ];

        $checks[] = [
            'title'  => Text::_('PLG_ZARDOZWEBMCP_CHECK_AJAX'),
            'detail' => Text::_('PLG_ZARDOZWEBMCP_CHECK_AJAX_DETAIL'),
            'level'  => ComponentHelper::isEnabled('com_ajax') ? 'ok' : 'fail',
        ];

        $checks[] = [
            'title'  => Text::_('PLG_ZARDOZWEBMCP_CHECK_FINDER'),
            'detail' => Text::_('PLG_ZARDOZWEBMCP_CHECK_FINDER_DETAIL'),
            'level'  => ComponentHelper::isEnabled('com_finder') ? 'ok' : 'warn',
        ];

        return $checks;
    }

    /**
     * Checks that depend on how this plugin and the site are configured.
     *
     * @return  array
     */
    private function configurationChecks(): array
    {
        $checks = [];
        $params = $this->form->getData();

        $token = trim((string) $params->get('params.origin_trial_token', ''));

        $checks[] = [
            'title'  => Text::_('PLG_ZARDOZWEBMCP_CHECK_TOKEN'),
            'detail' => Text::_('PLG_ZARDOZWEBMCP_CHECK_TOKEN_DETAIL'),
            'level'  => $token !== '' ? 'ok' : 'warn',
        ];

        $cacheOn = (int) Factory::getApplication()->get('caching', 0) > 0
            || PluginHelper::isEnabled('system', 'cache');

        $serverSide = \in_array((string) $params->get('params.injection_method', 'client'), ['server', 'both'], true);

        $checks[] = [
            'title'  => Text::_('PLG_ZARDOZWEBMCP_CHECK_CACHE'),
            'detail' => Text::_('PLG_ZARDOZWEBMCP_CHECK_CACHE_DETAIL'),
            'level'  => ($cacheOn && $serverSide) ? 'warn' : 'ok',
        ];

        $checks[] = [
            'title'  => Text::_('PLG_ZARDOZWEBMCP_CHECK_BROWSER'),
            'detail' => Text::_('PLG_ZARDOZWEBMCP_CHECK_BROWSER_DETAIL'),
            'level'  => 'warn',
        ];

        return $checks;
    }
}
