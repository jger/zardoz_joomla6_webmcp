/**
 * Shared helpers for the WebMCP modules.
 *
 * @copyright  (C) Zardoz. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

const PREFIX = '[WebMCP]';

/**
 * Reads the configuration injected by the plugin.
 *
 * @returns {object|null} The configuration, or null when nothing was injected.
 */
export function getConfig() {
	if (typeof Joomla === 'undefined' || typeof Joomla.getOptions !== 'function') {
		return null;
	}

	const config = Joomla.getOptions('plg_system_zardozwebmcp', null);

	if (!config || typeof config !== 'object') {
		return null;
	}

	return {
		endpoint: config.endpoint || '',
		root: config.root || window.location.origin,
		method: config.method || 'client',
		debug: Boolean(config.debug),
		annotations: config.annotations || {},
		tools: Array.isArray(config.tools) ? config.tools : [],
		forms: Array.isArray(config.forms) ? config.forms : [],
	};
}

/**
 * Creates a logger that stays silent unless debug mode is on.
 *
 * @param   {boolean}  debug  Whether debug logging is enabled.
 *
 * @returns {{log: Function, warn: Function}} The logger.
 */
export function createLogger(debug) {
	return {
		log(...args) {
			if (debug) {
				// eslint-disable-next-line no-console
				console.log(PREFIX, ...args);
			}
		},
		warn(...args) {
			if (debug) {
				// eslint-disable-next-line no-console
				console.warn(PREFIX, ...args);
			}
		},
	};
}

/**
 * Resolves the WebMCP model context object across API revisions.
 *
 * `navigator.modelContext` was deprecated in Chrome 150 in favour of
 * `document.modelContext`. Both are checked so the plugin keeps working on
 * either side of that change, and returns null when WebMCP is unavailable.
 *
 * @returns {object|null} The model context, or null.
 */
export function getModelContext() {
	const candidates = [
		typeof document !== 'undefined' ? document.modelContext : null,
		typeof navigator !== 'undefined' ? navigator.modelContext : null,
	];

	return candidates.find((ctx) => ctx && typeof ctx.registerTool === 'function') || null;
}

/**
 * Serialises a tool result for the agent.
 *
 * Agents receive strings, so structured payloads are JSON encoded.
 *
 * @param   {*}  value  The value to return.
 *
 * @returns {string} The serialised result.
 */
export function toResult(value) {
	if (typeof value === 'string') {
		return value;
	}

	try {
		return JSON.stringify(value);
	} catch (error) {
		return String(value);
	}
}

/**
 * Confirms a URL points at this site before an agent is allowed to follow it.
 *
 * @param   {string}  candidate  The URL supplied by the agent.
 *
 * @returns {URL|null} The parsed URL, or null when it is off-site or invalid.
 */
export function sameOriginUrl(candidate) {
	try {
		const url = new URL(candidate, window.location.href);

		if (url.origin !== window.location.origin) {
			return null;
		}

		if (url.protocol !== 'http:' && url.protocol !== 'https:') {
			return null;
		}

		return url;
	} catch (error) {
		return null;
	}
}
