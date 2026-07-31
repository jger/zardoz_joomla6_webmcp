<?php

/**
 * Integration test driver, executed inside the Joomla container.
 *
 * Usage:
 *   php setup.php install <path-to-zip>   Install the extension package
 *   php setup.php enable                  Enable the plugin, server-side mode
 *   php setup.php disable                 Disable the plugin again
 *   php setup.php seed                    Create the fixture page, print its URL
 *
 * The fixture page is an article whose body contains a form shaped exactly like
 * the Joomla contact form, so the test exercises the annotations the plugin
 * ships with by default rather than something invented for the test.
 *
 * @copyright  (C) Zardoz. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

const JOOMLA_ROOT = '/var/www/html';

// This is a test harness: nothing should fail quietly.
error_reporting(E_ALL);
ini_set('display_errors', '1');

\define('_JEXEC', 1);
\define('JPATH_BASE', JOOMLA_ROOT);

require_once JPATH_BASE . '/includes/defines.php';
require_once JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Installer\InstallerHelper;
use Joomla\CMS\Table\Category;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Session\SessionInterface;

$container = Factory::getContainer();

// framework.php registers the session services but leaves it to the entry point
// to choose one. Without this, resolving ConsoleApplication fails with
// "Resource 'Joomla\Session\SessionInterface' has not been registered".
// These are the same aliases cli/joomla.php sets up.
$container->alias('session', 'session.cli')
    ->alias('JSession', 'session.cli')
    ->alias(\Joomla\CMS\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\Session::class, 'session.cli')
    ->alias(SessionInterface::class, 'session.cli');

$app = $container->get(ConsoleApplication::class);
Factory::$application = $app;

// ConsoleApplication does this in execute(), which we never call because we
// drive the app directly rather than through a console command. Without it
// nothing under plugins/*/src is autoloadable, and the installer dies on the
// first `extension` group plugin it imports:
//   Class "Joomla\Plugin\Extension\Finder\Extension\Finder" not found
$app->createExtensionNamespaceMap();

$db = $container->get(DatabaseInterface::class);

$command = $argv[1] ?? '';

/**
 * Prints a message and exits with a failure code.
 *
 * @param   string  $message  The reason.
 *
 * @return  void
 */
function fail(string $message): void
{
    fwrite(STDERR, "setup.php: {$message}\n");
    exit(1);
}

switch ($command) {
    case 'install':
        $zip = $argv[2] ?? '';

        if ($zip === '' || !is_file($zip)) {
            fail("package not found: {$zip}");
        }

        $config  = Factory::getApplication()->getConfig();
        $tmpPath = $config->get('tmp_path');

        if (empty($tmpPath)) {
            $tmpPath = JOOMLA_ROOT . '/tmp';
            $config->set('tmp_path', $tmpPath);
        }

        if (!is_dir($tmpPath)) {
            @mkdir($tmpPath, 0777, true);
        }

        @chmod($tmpPath, 0777);

        $extractDir = $tmpPath . '/install_' . md5($zip . microtime());
        @mkdir($extractDir, 0777, true);

        $zipArchive = new \ZipArchive();
        $package    = [];

        if ($zipArchive->open($zip) === true) {
            $zipArchive->extractTo($extractDir);
            $zipArchive->close();
            $source = $extractDir;
        } else {
            $package = InstallerHelper::unpack($zip, true);

            if ($package === false) {
                fail("could not unpack {$zip}");
            }

            $source = $package['dir'] ?? $package['extractdir'] ?? '';
        }

        if ($source === '' || !is_dir($source)) {
            fail('unpacked, but no source directory found');
        }

        echo "unpacked to {$source}\n";
        echo "  contents: " . implode(', ', array_slice(array_diff(scandir($source) ?: [], ['.', '..']), 0, 20)) . "\n";

        $installer = new Installer();
        $installer->setDatabase($db);

        $ok = false;

        try {
            $ok = $installer->install($source);
        } catch (\Throwable $e) {
            fwrite(STDERR, '  exception: ' . \get_class($e) . ': ' . $e->getMessage() . "\n");
            fwrite(STDERR, '  at ' . $e->getFile() . ':' . $e->getLine() . "\n");
        }

        if (!$ok) {
            // ConsoleApplication prints enqueued messages instead of queuing
            // them, so the queue is usually empty here. Check every other
            // channel Joomla might have left a reason in.
            foreach ($app->getMessageQueue() as $message) {
                fwrite(STDERR, "  [{$message['type']}] {$message['message']}\n");
            }

            if (method_exists($installer, 'getErrors')) {
                foreach ((array) $installer->getErrors() as $error) {
                    fwrite(STDERR, "  installer error: {$error}\n");
                }
            }

            $manifest = $installer->getManifest();

            fwrite(
                STDERR,
                '  manifest: ' . ($manifest ? $manifest->getName() . ' / type=' . (string) $manifest['type'] : 'NOT FOUND') . "\n"
            );

            fail('installer reported a failure');
        }

        // Only the InstallerHelper::unpack() branch leaves a package file behind;
        // the ZipArchive branch extracted straight into $extractDir.
        InstallerHelper::cleanupInstall($package['packagefile'] ?? '', $package['extractdir'] ?? $source);

        echo "installed {$zip}\n";
        break;

    case 'verify':
        $row = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['extension_id', 'enabled', 'manifest_cache']))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('zardozwebmcp'))
        )->loadObject();

        if ($row === null) {
            fail('the plugin is not present in #__extensions');
        }

        $files = [
            JOOMLA_ROOT . '/plugins/system/zardozwebmcp/zardozwebmcp.xml',
            JOOMLA_ROOT . '/plugins/system/zardozwebmcp/services/provider.php',
            JOOMLA_ROOT . '/plugins/system/zardozwebmcp/src/Extension/ZardozWebmcp.php',
            JOOMLA_ROOT . '/media/plg_system_zardozwebmcp/js/webmcp.js',
        ];

        foreach ($files as $file) {
            if (!is_file($file)) {
                fail("expected file missing after install: {$file}");
            }
        }

        $version = json_decode((string) $row->manifest_cache)->version ?? '?';

        echo "registered as extension {$row->extension_id}, version {$version}, all files present\n";
        break;

    case 'enable':
    case 'disable':
        $enabled = $command === 'enable' ? 1 : 0;

        // Server-side injection writes the attributes into the HTML itself,
        // which is what makes this testable without a browser.
        $params = json_encode([
            'enabled_site'           => 1,
            'injection_method'       => 'server',
            'menu_assignment'        => 'all',
            'debug'                  => 0,
            'form_contact_enabled'   => 1,
            'form_contact_selector'  => 'form#contact-form',
            'form_contact_name'      => 'send_contact_message',
            'form_contact_autosubmit' => 0,
            'form_login_enabled'     => 0,
            'tool_search_enabled'    => 1,
            'tool_articles_enabled'  => 1,
            'tool_categories_enabled' => 1,
            'tool_navigate_enabled'  => 1,
            'tool_context_enabled'   => 1,
            'rate_limit'             => 60,
            'excerpt_length'         => 300,
        ], JSON_THROW_ON_ERROR);

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = :enabled')
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('zardozwebmcp'))
            ->bind(':enabled', $enabled, ParameterType::INTEGER)
            ->bind(':params', $params);

        $db->setQuery($query)->execute();

        if ($db->getAffectedRows() < 1) {
            // A no-op update still counts as success when the row already
            // matches, so check the plugin is actually registered.
            $check = $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('zardozwebmcp'));

            if ((int) $db->setQuery($check)->loadResult() === 0) {
                fail('the plugin is not registered - did the install step run?');
            }
        }

        echo "plugin {$command}d\n";
        break;

    case 'seed':
        // A published category to hang the fixture article on.
        $catId = (int) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__categories'))
                ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
                ->where($db->quoteName('published') . ' = 1')
                ->order($db->quoteName('lft') . ' ASC')
        )->loadResult();

        if ($catId === 0) {
            $category = new Category($db);
            $category->setLocation(1, 'last-child');
            $category->bind([
                'title'     => 'WebMCP Test',
                'alias'     => 'webmcp-test',
                'extension' => 'com_content',
                'published' => 1,
                'access'    => 1,
                'params'    => '{}',
                'metadata'  => '{}',
                'language'  => '*',
            ]);

            if (!$category->check() || !$category->store()) {
                fail('could not create a content category: ' . $category->getError());
            }

            $catId = (int) $category->id;
        }

        // A form shaped like the Joomla contact form, so the plugin's shipped
        // default selector and field descriptions are what get exercised.
        $form = <<<'HTML'
<form id="contact-form" action="/submit" method="post">
	<label for="contact-name">Name</label>
	<input type="text" name="jform[contact_name]" id="contact-name" required>
	<label for="contact-email">Email</label>
	<input type="email" name="jform[contact_email]" id="contact-email" required>
	<label for="contact-subject">Subject</label>
	<input type="text" name="jform[contact_subject]" id="contact-subject">
	<label for="contact-message">Message</label>
	<textarea name="jform[contact_message]" id="contact-message" rows="5"></textarea>
	<button type="submit">Send</button>
</form>
<form id="unrelated-form" action="/other" method="post">
	<input type="text" name="something">
	<button type="submit">Go</button>
</form>
HTML;

        $existing = (int) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('id'))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('alias') . ' = ' . $db->quote('webmcp-fixture'))
        )->loadResult();

        if ($existing === 0) {
            $now = Factory::getDate()->toSql();

            $author = (int) $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__users'))
                    ->order($db->quoteName('id') . ' ASC'),
                0,
                1
            )->loadResult();

            // Every text column that MySQL declares NOT NULL without a default
            // is set explicitly, so this survives strict mode.
            $row = (object) [
                'title'            => 'WebMCP Fixture',
                'alias'            => 'webmcp-fixture',
                'introtext'        => $form,
                'fulltext'         => '',
                'state'            => 1,
                'catid'            => $catId,
                'created'          => $now,
                'created_by'       => $author,
                'created_by_alias' => '',
                'modified'         => $now,
                'publish_up'       => $now,
                'access'           => 1,
                'language'         => '*',
                'images'           => '{}',
                'urls'             => '{}',
                'attribs'          => '{}',
                'metadata'         => '{}',
                'metakey'          => '',
                'metadesc'         => '',
                'note'             => 'Created by the WebMCP integration test',
            ];

            $db->insertObject('#__content', $row, 'id');
            $existing = (int) $row->id;
        }

        // Non-SEF URL: valid whatever the site's routing settings are.
        echo "index.php?option=com_content&view=article&id={$existing}&catid={$catId}\n";
        break;

    default:
        fail("unknown command '{$command}'");
}
