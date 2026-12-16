/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

/* global glpi_toast_info, glpi_toast_warning, glpi_toast_error, tinymce */

/**
 * Delay, in milliseconds, used to group close modifications in a single request.
 */
const SAVE_DELAY = 400;

/**
 * Maximum body size of a `keepalive` request, defined by the fetch specification.
 */
const KEEPALIVE_MAX_SIZE = 64 * 1024;

/**
 * Automatically save the fields of the ITIL object side panel as soon as they are modified.
 *
 * Only the modified fields are sent, in the background, one request at a time.
 * Fields are grouped by their root name (e.g. `items_id[Computer][]` belongs to `items_id`)
 * so array fields are always sent as a whole.
 */
export class ITILAutosave
{
    /** @type {HTMLFormElement} */
    #form;

    /** @type {HTMLElement} */
    #container;

    /** @type {string} */
    #url;

    /** @type {HTMLElement|null} */
    #status_element;

    /**
     * Last saved values, by root field name.
     * @type {Map<string, string>}
     */
    #saved_values;

    /**
     * Values being saved, by root field name.
     * @type {Map<string, string>}
     */
    #sending_values = new Map();

    #timer = null;
    #is_saving = false;
    #is_queued = false;
    #has_error = false;
    #needs_reload = false;
    #is_leaving = false;

    /**
     * @param {Object} options
     * @param {HTMLFormElement} options.form      Form that contains the fields
     * @param {HTMLElement}     options.container Element that contains the fields to save automatically
     * @param {string}          options.url       Autosave endpoint
     * @param {HTMLElement|null} options.status_element Element used to display the save status
     */
    constructor({form, container, url, status_element = null})
    {
        this.#form = form;
        this.#container = container;
        this.#url = url;
        this.#status_element = status_element;
        this.#saved_values = this.#getValues();

        this.#registerListeners();
        this.#container.dataset.autosaveReady = 'true';
    }

    #registerListeners()
    {
        // Native and jQuery triggered events (select2, flatpickr, ...)
        $(this.#container).on('change', ':input', (e) => {
            if (this.#isTracked(e.target)) {
                this.#scheduleSave();
            }
        });

        // Without the "Save" button, the Enter key would submit the form with its next submit button
        // (e.g. "Put in trashbin").
        $(this.#container).on('keydown', 'input', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (this.#isTracked(e.target)) {
                    this.#scheduleSave(0);
                }
            }
        });

        // Some fields are added or removed without any change event (e.g. linked items list)
        new MutationObserver(() => this.#scheduleSave()).observe(this.#container, {
            childList: true,
            subtree: true,
        });

        // Rich text fields are only synchronized with their textarea on form submit
        if (window.tinymce !== undefined) {
            tinymce.get().forEach((editor) => this.#registerEditor(editor));
            tinymce.on('AddEditor', ({editor}) => this.#registerEditor(editor));
        }

        window.addEventListener('beforeunload', (e) => this.#onBeforeUnload(e));
    }

    #registerEditor(editor)
    {
        const textarea = document.getElementById(editor.id);
        if (textarea === null || !this.#container.contains(textarea)) {
            return;
        }
        editor.on('change', () => {
            editor.save();
            this.#scheduleSave();
        });
    }

    /**
     * @param {Element} element
     * @returns {boolean}
     */
    #isTracked(element)
    {
        return element.name !== undefined
            && element.name !== ''
            && !this.#isIgnoredName(element.name)
            // Fields of modals (e.g. actor notification settings) are saved through another field
            && element.closest('.modal') === null;
    }

    /**
     * @param {string} name
     * @returns {boolean}
     */
    #isIgnoredName(name)
    {
        return name.startsWith('_notifications_');
    }

    /**
     * Get the current values of the form, serialized by root field name.
     *
     * @returns {Map<string, string>}
     */
    #getValues()
    {
        const grouped = new Map();
        for (const [name, value] of new FormData(this.#form)) {
            if (typeof value !== 'string' || this.#isIgnoredName(name)) {
                continue;
            }
            const root = name.split('[')[0];
            if (!grouped.has(root)) {
                grouped.set(root, []);
            }
            grouped.get(root).push([name, value]);
        }

        const values = new Map();
        for (const [root, entries] of grouped) {
            values.set(root, JSON.stringify(entries));
        }
        return values;
    }

    /**
     * @param {Map<string, string>} values
     * @returns {string[]} Root names of the fields that differ from the saved values
     */
    #getModifiedFields(values)
    {
        return [...values.keys()].filter((root) => {
            const reference = this.#sending_values.has(root)
                ? this.#sending_values.get(root)
                : this.#saved_values.get(root);
            return values.get(root) !== reference;
        });
    }

    #hasUnsavedChanges()
    {
        return this.#getModifiedFields(this.#getValues()).length > 0;
    }

    #scheduleSave(delay = SAVE_DELAY)
    {
        clearTimeout(this.#timer);
        this.#timer = setTimeout(() => this.#save(), delay);
    }

    async #save()
    {
        clearTimeout(this.#timer);
        if (this.#is_saving) {
            this.#is_queued = true;
            return;
        }

        const values = this.#getValues();
        const modified_fields = this.#getModifiedFields(values);
        if (modified_fields.length === 0) {
            this.#reloadIfNeeded();
            return;
        }

        const body = new URLSearchParams();
        for (const root of modified_fields) {
            this.#sending_values.set(root, values.get(root));
            for (const [name, value] of JSON.parse(values.get(root))) {
                body.append(name, value);
            }
        }

        this.#is_saving = true;
        this.#setStatus('saving');
        try {
            const body_string = body.toString();
            const response = await fetch(this.#url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body_string,
                // Let the request complete if the user leaves the page
                keepalive: body_string.length < KEEPALIVE_MAX_SIZE,
            });
            const data = await response.json();

            if (data.redirect) {
                this.#is_leaving = true;
                window.location.assign(data.redirect);
                return;
            }

            if (data.success) {
                for (const root of modified_fields) {
                    this.#saved_values.set(root, values.get(root));
                }
            }
            this.#has_error = !data.success;
            this.#needs_reload = this.#needs_reload || data.reload;
            this.#displayMessages(data.messages);
            this.#setStatus(data.success ? 'saved' : 'error');
        } catch {
            this.#has_error = true;
            this.#setStatus('error');
            glpi_toast_error(__('Unable to save the changes.'));
        } finally {
            this.#is_saving = false;
            this.#sending_values.clear();
        }

        if (this.#is_queued) {
            this.#is_queued = false;
            this.#save();
        } else {
            this.#reloadIfNeeded();
        }
    }

    /**
     * Reload the page to reflect the changes made on server side (template, status, ...),
     * unless the user is writing in the timeline.
     */
    #reloadIfNeeded()
    {
        if (!this.#needs_reload || this.#is_saving || this.#hasUnsavedChanges()) {
            return;
        }
        this.#needs_reload = false;

        const has_opened_timeline_form = $('#new-itilobject-form > .collapse.show').length > 0
            || $('.timeline-item .edit-content').filter((i, c) => c.textContent.trim().length > 0).length > 0;
        if (has_opened_timeline_form) {
            glpi_toast_info(__('Changes saved. Reload the page to see all of them.'));
            return;
        }

        this.#is_leaving = true;
        window.location.reload();
    }

    /**
     * @param {{info?: string[], warning?: string[], error?: string[]}} messages
     */
    #displayMessages(messages = {})
    {
        (messages.error ?? []).forEach((message) => glpi_toast_error(message));
        (messages.warning ?? []).forEach((message) => glpi_toast_warning(message));
        (messages.info ?? []).forEach((message) => glpi_toast_info(message));
    }

    /**
     * @param {'saving'|'saved'|'error'} state
     */
    #setStatus(state)
    {
        if (this.#status_element === null) {
            return;
        }

        const states = {
            saving: ['spinner-border spinner-border-sm', __('Saving...')],
            saved:  ['ti ti-check text-success', __('Saved')],
            error:  ['ti ti-alert-triangle text-danger', __('Not saved')],
        };
        const [icon_class, label] = states[state];

        const icon = document.createElement('i');
        icon.className = `${icon_class} me-1`;
        icon.setAttribute('aria-hidden', 'true');
        const text = document.createElement('span');
        text.textContent = label;
        this.#status_element.replaceChildren(icon, text);
    }

    /**
     * @param {BeforeUnloadEvent} e
     */
    #onBeforeUnload(e)
    {
        if (this.#is_leaving) {
            return;
        }

        // Values being saved are not lost: the request is kept alive after the page is left
        const has_unsaved_changes = this.#hasUnsavedChanges();
        if (this.#has_error || (this.#is_saving && has_unsaved_changes)) {
            // The last modifications would be lost
            e.preventDefault();
        } else if (has_unsaved_changes) {
            // Modification done just before leaving (e.g. text field blurred by a click on a link).
            // The request is sent synchronously and kept alive after the page is left.
            this.#save();
        }
    }
}
