/**
 * Declarative WebMCP API: annotates existing site forms.
 *
 * Adding `toolname` and `tooldescription` to a form is all it takes for the
 * browser to expose it as a tool; the fields become the tool's parameters.
 * Removing either attribute unregisters the tool again.
 *
 * @copyright  (C) Zardoz. All rights reserved.
 * @license    GNU General Public License version 2 or later
 */

import { toResult } from './util.js';

/**
 * Annotates every configured form found in the document.
 *
 * @param   {object}  config  The plugin configuration.
 * @param   {object}  logger  The logger.
 *
 * @returns {number} How many forms were annotated.
 */
export function annotateForms(config, logger) {
	let count = 0;

	config.forms.forEach((definition) => {
		let matches;

		try {
			matches = document.querySelectorAll(definition.selector);
		} catch (error) {
			logger.warn(`Invalid CSS selector "${definition.selector}".`, error);

			return;
		}

		if (!matches.length) {
			logger.log(`No form matched "${definition.selector}" on this page.`);

			return;
		}

		matches.forEach((form) => {
			if (annotate(form, definition, logger)) {
				count += 1;
			}
		});
	});

	return count;
}

/**
 * Applies the WebMCP attributes to a single form.
 *
 * @param   {HTMLFormElement}  form        The form.
 * @param   {object}           definition  The configured annotation.
 * @param   {object}           logger      The logger.
 *
 * @returns {boolean} True when the form was annotated by this call.
 */
function annotate(form, definition, logger) {
	if (!definition.toolname || !definition.tooldescription) {
		logger.warn('A form annotation is missing its name or description, skipping.', definition);

		return false;
	}

	// The server-side injection method may have done this already.
	if (form.hasAttribute('toolname')) {
		return false;
	}

	form.setAttribute('toolname', definition.toolname);
	form.setAttribute('tooldescription', definition.tooldescription);

	if (definition.autosubmit) {
		form.setAttribute('toolautosubmit', '');
	}

	(definition.params || []).forEach((param) => {
		if (!param.field || !param.description) {
			return;
		}

		const field = form.querySelector(`[name="${cssEscape(param.field)}"]`);

		if (field) {
			field.setAttribute('toolparamdescription', param.description);
		} else {
			logger.log(`Field "${param.field}" not present in "${definition.toolname}".`);
		}
	});

	attachSubmitGuard(form, logger);

	logger.log(`Annotated form as tool "${definition.toolname}".`, form);

	return true;
}

/**
 * Reports validation problems back to the agent instead of failing silently.
 *
 * When a human submits the form nothing changes: the guard only intervenes for
 * submissions the browser flags as agent invoked.
 *
 * @param   {HTMLFormElement}  form    The form.
 * @param   {object}           logger  The logger.
 *
 * @returns {void}
 */
function attachSubmitGuard(form, logger) {
	if (form.dataset.webmcpGuard === '1') {
		return;
	}

	form.dataset.webmcpGuard = '1';

	form.addEventListener('submit', (event) => {
		if (!event.agentInvoked || typeof event.respondWith !== 'function') {
			return;
		}

		if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
			event.preventDefault();

			const problems = Array.from(form.elements)
				.filter((element) => typeof element.willValidate === 'boolean' && element.willValidate && !element.validity.valid)
				.map((element) => ({
					field: element.name || element.id || null,
					problem: element.validationMessage,
				}));

			logger.log('Agent submission blocked by validation.', problems);

			event.respondWith(
				Promise.resolve(
					toResult({
						error: 'The form was not submitted because some fields are invalid.',
						fields: problems,
					})
				)
			);

			form.reportValidity();
		}
	});
}

/**
 * Escapes a value for safe use inside an attribute selector.
 *
 * Joomla field names contain brackets, for example `jform[contact_name]`.
 *
 * @param   {string}  value  The raw attribute value.
 *
 * @returns {string} The escaped value.
 */
function cssEscape(value) {
	return String(value).replace(/["\\]/g, '\\$&');
}

/**
 * Listens for the browser's tool lifecycle events.
 *
 * @param   {object}  logger  The logger.
 *
 * @returns {void}
 */
export function watchToolEvents(logger) {
	window.addEventListener('toolactivated', (event) => {
		logger.log(`Tool "${event.toolName}" activated.`);

		const form = document.querySelector(`form[toolname="${cssEscape(event.toolName)}"]`);

		if (form) {
			form.classList.add('webmcp-tool-active');
			form.scrollIntoView({ block: 'center', behavior: 'smooth' });
		}

		document.dispatchEvent(
			new CustomEvent('joomla:webmcp-tool-activated', { detail: { toolName: event.toolName } })
		);
	});

	window.addEventListener('toolcancel', (event) => {
		logger.log(`Tool "${event.toolName}" cancelled.`);

		document.querySelectorAll('form.webmcp-tool-active').forEach((form) => {
			form.classList.remove('webmcp-tool-active');
		});

		document.dispatchEvent(
			new CustomEvent('joomla:webmcp-tool-cancelled', { detail: { toolName: event.toolName } })
		);
	});
}
