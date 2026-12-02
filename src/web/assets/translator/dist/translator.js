/**
 * AI Translator CP UI: bulk modal (element action), entry sidebar modal,
 * and per-field translate buttons.
 */
(function () {
    if (typeof Craft === 'undefined') {
        return;
    }

    const FIELD_TYPES = {
        'craft\\fields\\PlainText': 'text',
        'craft\\ckeditor\\Field': 'html',
        'craft\\redactor\\Field': 'html',
    };

    const config = () => window.AiTranslatorConfig || {sites: [], primarySiteId: null, defaultMode: 'draft', defaultOverwrite: false};

    const t = (message) => Craft.t('ai-translator', message);

    Craft.AiTranslator = {
        /**
         * Bulk element action: translate selected elements FROM the current
         * index site TO the selected target sites (via queue jobs).
         */
        openBulkModal(elementIds, sourceSiteId, elementType) {
            sourceSiteId = parseInt(sourceSiteId, 10);
            const cfg = config();
            const targets = cfg.sites.filter((site) => site.id !== sourceSiteId);

            if (!targets.length) {
                Craft.cp.displayError(t('There are no other sites to translate to.'));
                return;
            }

            const siteCheckboxes = targets.map((site) =>
                `<div><label><input type="checkbox" name="targetSiteIds[]" value="${site.id}"> ${Craft.escapeHtml(site.name)} <span class="light">(${site.language})</span></label></div>`
            ).join('');

            this._openModal({
                title: t('Translate with AI'),
                intro: Craft.t('ai-translator', '{count} elements selected.', {count: elementIds.length}),
                body: `
                    <div class="field">
                        <div class="heading"><label>${t('Translate to')}</label></div>
                        ${siteCheckboxes}
                    </div>
                    ${this._modeFields()}
                `,
                onSubmit: (form, close, setBusy) => {
                    const targetSiteIds = [...form.querySelectorAll('input[name="targetSiteIds[]"]:checked')].map((el) => parseInt(el.value, 10));

                    if (!targetSiteIds.length) {
                        Craft.cp.displayError(t('Select at least one target site.'));
                        return;
                    }

                    setBusy(true);

                    Craft.sendActionRequest('POST', 'ai-translator/translate/bulk', {
                        data: {
                            elementIds: elementIds,
                            elementType: elementType || null,
                            sourceSiteId: sourceSiteId,
                            targetSiteIds: targetSiteIds,
                            mode: form.querySelector('input[name="mode"]:checked').value,
                            overwrite: form.querySelector('input[name="overwrite"]').checked ? 1 : 0,
                        },
                    }).then((response) => {
                        Craft.cp.displayNotice(response.data.message);
                        close();
                        // Show Craft's job progress indicator right away instead of on its next poll
                        if (Craft.cp.trackJobProgress) {
                            Craft.cp.trackJobProgress(false, true);
                        }
                    }).catch((error) => {
                        setBusy(false);
                        Craft.cp.displayError(error?.response?.data?.message || t('Translation failed.'));
                    });
                },
            });
        },

        /**
         * Entry sidebar: translate the current entry/site FROM a chosen
         * source site (synchronous, page reloads afterwards).
         */
        openSidebarModal(elementId, siteId, elementType) {
            siteId = parseInt(siteId, 10);
            const cfg = config();
            const sources = cfg.sites.filter((site) => site.id !== siteId);

            if (!sources.length) {
                Craft.cp.displayError(t('There are no other sites to translate from.'));
                return;
            }

            const defaultSourceId = sources.some((site) => site.id === cfg.primarySiteId) ? cfg.primarySiteId : sources[0].id;
            const sourceOptions = sources.map((site) =>
                `<option value="${site.id}"${site.id === defaultSourceId ? ' selected' : ''}>${Craft.escapeHtml(site.name)} (${site.language})</option>`
            ).join('');

            this._openModal({
                title: t('Translate with AI'),
                intro: t('Translate this entry from another site.'),
                body: `
                    <div class="field">
                        <div class="heading"><label>${t('Translate from')}</label></div>
                        <div class="select"><select name="sourceSiteId">${sourceOptions}</select></div>
                    </div>
                    ${this._modeFields()}
                `,
                onSubmit: (form, close, setBusy) => {
                    setBusy(true);

                    Craft.sendActionRequest('POST', 'ai-translator/translate/element', {
                        data: {
                            elementId: elementId,
                            elementType: elementType || null,
                            sourceSiteId: parseInt(form.querySelector('select[name="sourceSiteId"]').value, 10),
                            targetSiteId: siteId,
                            mode: form.querySelector('input[name="mode"]:checked').value,
                            overwrite: form.querySelector('input[name="overwrite"]').checked ? 1 : 0,
                        },
                    }).then((response) => {
                                                Craft.cp.displayNotice(response.data.message);
                        window.location.reload();
                    }).catch((error) => {
                        setBusy(false);
                        Craft.cp.displayError(error?.response?.data?.message || t('Translation failed.'));
                    });
                },
            });
        },

        _modeFields() {
            const cfg = config();

            return `
                <div class="field">
                    <div class="heading"><label>${t('Save as')}</label></div>
                    <div><label><input type="radio" name="mode" value="draft"${cfg.defaultMode === 'draft' ? ' checked' : ''}> ${t('Draft (review before publishing)')}</label></div>
                    <div><label><input type="radio" name="mode" value="save"${cfg.defaultMode === 'save' ? ' checked' : ''}> ${t('Save directly')}</label></div>
                </div>
                <div class="field">
                    <div><label><input type="checkbox" name="overwrite"${cfg.defaultOverwrite ? ' checked' : ''}> ${t('Overwrite existing translations')}</label></div>
                </div>
            `;
        },

        _openModal(options) {
            // Defer a tick: when opened from the element-action menu, the menu
            // closing would otherwise pop our modal off the Garnish UI layer stack
            setTimeout(() => this._createModal(options), 50);
        },

        _createModal({title, intro, body, onSubmit}) {
            const container = document.createElement('form');
            container.className = 'modal fitted ai-translator-modal';
            container.innerHTML = `
                <div class="body">
                    <h1>${title}</h1>
                    <p class="light">${intro}</p>
                    ${body}
                </div>
                <div class="footer">
                    <div class="buttons right">
                        <button type="button" class="btn cancel-btn">${t('Cancel')}</button>
                        <button type="submit" class="btn submit"><div class="label">${t('Translate')}</div><div class="spinner spinner-absolute"></div></button>
                    </div>
                </div>
            `;

            let busy = false;

            const modal = new Garnish.Modal(container, {
                hideOnEsc: true,
                hideOnShadeClick: true,
            });

            const close = () => {
                if (busy) {
                    return;
                }
                modal.hide();
                modal.destroy();
                container.remove();
            };

            // Minimal loader: Craft's spinner on the submit button; the modal
            // can't be closed while the request runs
            const submit = container.querySelector('button[type="submit"]');

            const setBusy = (isBusy) => {
                busy = isBusy;
                modal.settings.hideOnEsc = !isBusy;
                modal.settings.hideOnShadeClick = !isBusy;
                submit.classList.toggle('loading', isBusy);
                submit.setAttribute('aria-busy', isBusy ? 'true' : 'false');
                container.querySelectorAll('button').forEach((button) => {
                    button.disabled = isBusy;
                });
            };

            container.querySelector('.cancel-btn').addEventListener('click', close);
            container.addEventListener('submit', (event) => {
                event.preventDefault();
                onSubmit(container, close, setBusy);
            });
        },

        /**
         * Adds a small translate button to supported fields on element edit pages.
         * Translates the field's current content into the language of the site
         * being edited, from the primary site's language.
         */
        initFieldButtons() {
            const cfg = config();
            const siteId = Craft.siteId ? parseInt(Craft.siteId, 10) : null;

            if (!siteId || !cfg.sites.length) {
                return;
            }

            const currentSite = cfg.sites.find((site) => site.id === siteId);
            const primarySite = cfg.sites.find((site) => site.id === cfg.primarySiteId);

            // No point translating within the primary/same language
            if (!currentSite || !primarySite || currentSite.language === primarySite.language) {
                return;
            }

            const scan = () => {
                document.querySelectorAll('#main-form .field[data-type]').forEach((field) => {
                    const format = FIELD_TYPES[field.getAttribute('data-type')];

                    if (!format || field.querySelector(':scope > .heading .ai-translator-field-btn')) {
                        return;
                    }

                    const heading = field.querySelector(':scope > .heading');

                    if (!heading) {
                        return;
                    }

                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn small ai-translator-field-btn';
                    button.innerHTML = `<div class="label">${t('Translate')}</div><div class="spinner spinner-absolute"></div>`;
                    button.title = Craft.t('ai-translator', 'Translate with AI from {site}', {site: primarySite.name});
                    button.addEventListener('click', () => this._translateField(field, format, button, siteId, cfg.primarySiteId));
                    heading.appendChild(button);
                });
            };

            scan();

            // Fields (CKEditor especially) can render late; rescan on DOM changes
            const main = document.querySelector('#main-form');
            if (main) {
                let timeout = null;
                new MutationObserver(() => {
                    clearTimeout(timeout);
                    timeout = setTimeout(scan, 250);
                }).observe(main, {childList: true, subtree: true});
            }
        },

        _translateField(field, format, button, targetSiteId, sourceSiteId) {
            let getValue;
            let setValue;

            if (format === 'html') {
                const editable = field.querySelector('.ck-editor__editable');
                const editor = editable && editable.ckeditorInstance;

                if (editor) {
                    getValue = () => editor.getData();
                    setValue = (value) => editor.setData(value);
                } else {
                    const textarea = field.querySelector('textarea');
                    if (!textarea) {
                        return;
                    }
                    getValue = () => textarea.value;
                    setValue = (value) => {
                        textarea.value = value;
                        textarea.dispatchEvent(new Event('input', {bubbles: true}));
                    };
                }
            } else {
                const input = field.querySelector('textarea, input[type="text"]');
                if (!input) {
                    return;
                }
                getValue = () => input.value;
                setValue = (value) => {
                    input.value = value;
                    input.dispatchEvent(new Event('input', {bubbles: true}));
                };
            }

            const text = getValue();

            if (!text || !text.trim()) {
                Craft.cp.displayError(t('Nothing to translate.'));
                return;
            }

            button.classList.add('loading');
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');

            Craft.sendActionRequest('POST', 'ai-translator/translate/text', {
                data: {
                    text: text,
                    format: format,
                    targetSiteId: targetSiteId,
                    sourceSiteId: sourceSiteId,
                },
            }).then((response) => {
                setValue(response.data.translation);
            }).catch((error) => {
                Craft.cp.displayError(error?.response?.data?.message || t('Translation failed.'));
            }).finally(() => {
                button.classList.remove('loading');
                button.disabled = false;
                button.setAttribute('aria-busy', 'false');
            });
        },
    };

    Garnish.$doc.ready(() => {
        // Entry sidebar button
        document.addEventListener('click', (event) => {
            const button = event.target.closest('.ai-translator-sidebar-btn');

            if (button) {
                event.preventDefault();
                Craft.AiTranslator.openSidebarModal(
                    parseInt(button.getAttribute('data-element-id'), 10),
                    parseInt(button.getAttribute('data-site-id'), 10),
                    button.getAttribute('data-element-type')
                );
            }
        });

        Craft.AiTranslator.initFieldButtons();
    });
})();
