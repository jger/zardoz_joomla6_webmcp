/**
 * Imperative WebMCP API: registers the site's discovery tools.
 *
 * Every tool is read-only apart from `navigate_to`, and every tool name,
 * description and limit comes from the plugin's configuration.
 *
 * @copyright  (C) Zardoz. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

import { getModelContext, toResult, sameOriginUrl } from './util.js';

/**
 * Registers all configured imperative tools with the browser.
 *
 * @param   {object}  config  The plugin configuration.
 * @param   {object}  logger  The logger.
 *
 * @returns {Promise<boolean>} True when at least one tool was registered.
 */
export async function registerTools(config, logger) {
	const modelContext = getModelContext();

	if (!modelContext) {
		logger.warn('No modelContext on this browser, skipping imperative tools.');

		return false;
	}

	if (!config.tools.length) {
		return false;
	}

	let registered = 0;

	for (const tool of config.tools) {
		const definition = {
			name: tool.name,
			description: tool.description,
			inputSchema: tool.inputSchema,
			annotations: {
				readOnlyHint: Boolean(tool.readOnly),
				untrustedContentHint: Boolean(config.annotations.untrustedContentHint),
			},
			execute: (args) => execute(tool, args || {}, config, logger),
		};

		try {
			// eslint-disable-next-line no-await-in-loop
			await modelContext.registerTool(definition);
			registered += 1;
			logger.log(`Registered tool "${tool.name}".`);
		} catch (error) {
			logger.warn(`Could not register tool "${tool.name}":`, error);
		}
	}

	return registered > 0;
}

/**
 * Runs a tool.
 *
 * @param   {object}  tool    The tool definition.
 * @param   {object}  args    The arguments supplied by the agent.
 * @param   {object}  config  The plugin configuration.
 * @param   {object}  logger  The logger.
 *
 * @returns {Promise<string>} The tool result.
 */
async function execute(tool, args, config, logger) {
	logger.log(`Executing "${tool.name}" with`, args);

	try {
		if (tool.kind === 'client') {
			return executeClientTool(tool, args, logger);
		}

		return await executeAjaxTool(tool, args, config);
	} catch (error) {
		logger.warn(`Tool "${tool.name}" failed:`, error);

		return toResult({ error: `The tool could not complete: ${error.message}` });
	}
}

/**
 * Runs a tool that is backed by the plugin's com_ajax endpoint.
 *
 * @param   {object}  tool    The tool definition.
 * @param   {object}  args    The arguments supplied by the agent.
 * @param   {object}  config  The plugin configuration.
 *
 * @returns {Promise<string>} The tool result.
 */
async function executeAjaxTool(tool, args, config) {
	const url = new URL(config.endpoint, window.location.origin);

	url.searchParams.set('tool', tool.id);

	Object.entries({ ...(tool.defaults || {}), ...args }).forEach(([key, value]) => {
		if (value !== null && value !== undefined && value !== '') {
			url.searchParams.set(key, String(value));
		}
	});

	const response = await fetch(url.toString(), {
		method: 'GET',
		credentials: 'same-origin',
		headers: { Accept: 'application/json' },
	});

	if (!response.ok) {
		return toResult({ error: `The site returned HTTP ${response.status}.` });
	}

	const payload = await response.json();

	// com_ajax wraps every plugin result in { success, message, messages, data }.
	if (payload && payload.success === false) {
		return toResult({ error: payload.message || 'The request was rejected.' });
	}

	const data = Array.isArray(payload?.data) ? payload.data[0] : payload?.data;

	return toResult(data ?? { error: 'The site returned an empty response.' });
}

/**
 * Runs a tool that is handled entirely in the page.
 *
 * @param   {object}  tool    The tool definition.
 * @param   {object}  args    The arguments supplied by the agent.
 * @param   {object}  logger  The logger.
 *
 * @returns {string} The tool result.
 */
function executeClientTool(tool, args, logger) {
	if (tool.id === 'navigate') {
		const target = sameOriginUrl(args.url);

		if (!target) {
			return toResult({
				error: 'Navigation was refused. Only URLs on this site can be opened, and they must come from a previous tool result.',
			});
		}

		logger.log('Navigating to', target.href);
		window.location.assign(target.href);

		return toResult({ navigated: target.href });
	}

	if (tool.id === 'context') {
		return toResult(collectPageContext());
	}

	return toResult({ error: `Unknown client tool "${tool.id}".` });
}

/**
 * Describes the page currently on screen.
 *
 * @returns {object} A compact description of the page.
 */
function collectPageContext() {
	const description = document.querySelector('meta[name="description"]');

	const headings = Array.from(document.querySelectorAll('main h1, main h2, h1, h2'))
		.slice(0, 25)
		.map((node) => node.textContent.trim())
		.filter((text) => text.length > 0);

	const forms = Array.from(document.querySelectorAll('form[toolname]')).map((form) => ({
		tool: form.getAttribute('toolname'),
		purpose: form.getAttribute('tooldescription'),
	}));

	return {
		title: document.title,
		url: window.location.href,
		description: description ? description.getAttribute('content') : null,
		language: document.documentElement.lang || null,
		headings: Array.from(new Set(headings)),
		formTools: forms,
	};
}
