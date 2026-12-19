/**
 * Univerzální modul pro správu interaktivních seznamů s výběrem a hromadnými akcemi.
 * @param {object} options Konfigurace modulu.
 */
function initializeListView(options) {
    const {
        containerSelector,
        tableSelector,
        checkboxSelector,
        checkAllSelector,
        contextualActionsSelector,
        selectionCounterSelector,
        bulkActions,
        selectionLabel
    } = options;

    function enhanceRowLinks() {
        const $container = $(containerSelector);
        if (!$container.length) return;

        $container.find(`${tableSelector} tbody tr[data-href]`).each(function () {
            const href = $(this).data('href');
            if (!href) return;
            const target = $(this).data('target');

            $(this).children('td').each(function () {
                const $td = $(this);
                // Přeskočíme buňky s checkboxy, tlačítky nebo již existujícími odkazy
                if ($td.find('input, a, button, select').length > 0) {
                    return;
                }
                const $link = $('<a></a>')
                    .attr('href', href)
                    .addClass('row-link-wrapper text-reset text-decoration-none d-block');
                if (target) {
                    $link.attr('target', target);
                }
                $td.wrapInner($link);
            });
        });
    }

    function updateSelectionMode() {
        const $container = $(containerSelector);
        if (!$container.length) return;

        const $table = $container.find(tableSelector);
        const $contextualActions = $container.find(contextualActionsSelector);
        const $checkboxes = $container.find(checkboxSelector);
        const $selectionCounter = $container.find(selectionCounterSelector);
        const selectedCount = $checkboxes.filter(':checked').length;

        if (selectedCount > 0) {
            $table.addClass('selection-mode');
            $contextualActions.slideDown(200);

            let label = selectedCount === 1 ? ` ${selectionLabel.one}` : (selectedCount < 5 ? ` ${selectionLabel.few}` : ` ${selectionLabel.many}`);
            $selectionCounter.text(selectedCount + label);
        } else {
            $table.removeClass('selection-mode');
            $contextualActions.slideUp(200);
        }
    }

    // Delegování událostí na statický prvek (document), aby handlery fungovaly i po AJAXovém překreslení.
    $(document).on('click', `${containerSelector} ${checkAllSelector}`, function () {
        $(containerSelector).find(checkboxSelector).prop('checked', $(this).prop('checked'));
        updateSelectionMode();
    });

    $(document).on('change', `${containerSelector} ${checkboxSelector}`, function () {
        updateSelectionMode();
    });

    $(document).on('click', `${containerSelector} ${tableSelector} tbody tr`, function (e) {
        const $target = $(e.target);
        const $rowLink = $target.closest('a.row-link-wrapper');

        // Nespouštět při kliknutí na jiné interaktivní prvky (checkboxy, tlačítka, vlastní odkazy)
        if ($target.closest('input, button, select').length || ($target.closest('a').length && !$rowLink.length)) {
            return;
        }

        const $table = $(this).closest(tableSelector);
        // Pokud je tabulka v "režimu výběru", kliknutí na řádek přepne checkbox.
        if ($table.hasClass('selection-mode')) {
            if ($rowLink.length) {
                e.preventDefault();
            }
            const $checkbox = $(this).find(checkboxSelector);
            $checkbox.prop('checked', !$checkbox.prop('checked')).trigger('change');
        } else {
            // Pokud uživatel klikl přímo na nativní odkaz .row-link-wrapper, necháme prohlížeč provést navigaci (vč. Ctrl+klik)
            if ($rowLink.length) {
                return;
            }
            // Fallback při kliknutí do okraje buňky mimo text odkazu
            const href = $(this).data('href');
            const target = $(this).data('target');
            if (href) {
                if (target === '_blank' || e.ctrlKey || e.metaKey) {
                    window.open(href, '_blank');
                } else {
                    window.location.href = href;
                }
            }
        }
    });

    // Podpora prostředního tlačítka myši i při kliknutí do okraje buňky mimo <a>
    $(document).on('auxclick', `${containerSelector} ${tableSelector} tbody tr[data-href]`, function (e) {
        if (e.which !== 2) return;
        const $target = $(e.target);
        if ($target.closest('a, input, button, select').length) return;
        const href = $(this).data('href');
        if (href) {
            window.open(href, '_blank');
        }
    });

    // Dynamické navázání událostí na tlačítka hromadných akcí
    if (bulkActions && bulkActions.length > 0) {
        bulkActions.forEach(action => {
            $(document).on('click', `${containerSelector} ${action.buttonSelector}`, function () {
                if (confirm(action.confirmationMessage)) {
                    const selectedItems = $(`${containerSelector} ${checkboxSelector}:checked`).map(function () {
                        return $(this).val();
                    }).get();

                    if (selectedItems.length > 0) {
                        const url = $(this).data('href');
                        $.nette.ajax({
                            url: url,
                            data: { [action.dataKey]: selectedItems }
                        });
                    }
                }
            });
        });
    }

    // Inicializace stavu po načtení stránky nebo po AJAXu
    enhanceRowLinks();
    updateSelectionMode();
    $(document).ajaxComplete(function (event, xhr, settings) {
        if (settings.nette && settings.nette.snippets) {
            for (const snippetId in settings.nette.snippets) {
                // Zkontrolujeme, zda ID překresleného snippetu odpovídá našemu kontejneru.
                if ($('#' + snippetId).is(containerSelector)) {
                    enhanceRowLinks();
                    updateSelectionMode();
                    return; // Náš kontejner byl nalezen a aktualizován, můžeme skončit.
                }
            }
        }
    });
}