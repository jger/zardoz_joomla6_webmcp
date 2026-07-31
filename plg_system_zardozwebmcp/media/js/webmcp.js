/**
 * Entry point for the Joomla WebMCP plugin.
 *
 * Progressive enhancement only: on a browser without WebMCP nothing here has
 * any visible effect, and the site behaves exactly as it did before.
 *
 * @copyright  (C) Zardoz. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

import { getConfig, createLogger, getModelContext } from './util.js';
import { registerTools } from './imperative.js';
import { annotateForms, watchToolEvents } from './declarative.js';

const config = getConfig();

if (config) {
	const logger = createLogger(config.debug);

	// In "server" mode PHP has already written the attributes into the HTML,
	// so the browser must not touch the forms a second time.
	const annotateHere = config.method !== 'server';

	const start = () => {
		const annotated = annotateHere ? annotateForms(config, logger) : 0;

		watchToolEvents(logger);

		registerTools(config, logger).then((registered) => {
			logger.log(
				`Ready. ${annotated} form tool(s) annotated, imperative tools ${registered ? 'registered' : 'not registered'}.`
			);

			if (config.debug && !getModelContext()) {
				logger.warn(
					'WebMCP is not exposed by this browser. Enable chrome://flags/#enable-webmcp-testing, or add an origin trial token in the plugin settings.'
				);

				// WebMCP is unavailable in documents that opt out of origin
				// isolation, which is worth ruling out before anything else.
				if (window.originAgentCluster === false) {
					logger.warn(
						'This page is not origin isolated, which disables WebMCP. Remove the "Origin-Agent-Cluster: ?0" response header from your server configuration.'
					);
				}
			}
		});
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start, { once: true });
	} else {
		start();
	}

	// Re-annotate forms that arrive later, for example inside modals or after
	// an AJAX driven page update.
	const observer = new MutationObserver((mutations) => {
		const hasNewForm = mutations.some((mutation) =>
			Array.from(mutation.addedNodes).some(
				(node) =>
					node.nodeType === Node.ELEMENT_NODE &&
					(node.tagName === 'FORM' || (node.querySelector && node.querySelector('form')))
			)
		);

		if (hasNewForm) {
			annotateForms(config, logger);
		}
	});

	if (annotateHere && config.forms.length) {
		observer.observe(document.documentElement, { childList: true, subtree: true });
	}
}
