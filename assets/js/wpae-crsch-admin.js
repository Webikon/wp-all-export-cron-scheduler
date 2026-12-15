
jQuery(function ($) {
    var exportsList = $('#wpae-crsch-exports-list');

    // Add export item
    $(document).on('click', '.js-wpae-crsch-add-item', function (e) {
        e.preventDefault();

        // Next free index: the item count would collide with an existing item after one was removed,
        // and the new item would overwrite it on save
        var nextIndex = 0;

        exportsList.find('.wpae-crsch-input[name]').each(function () {
            var match = this.name.match(/^wpae_cron_scheduler_exports\[(\d+)\]/);

            if (match) {
                nextIndex = Math.max(nextIndex, parseInt(match[1], 10) + 1);
            }
        });

        var newItem = $('.wpae-crsch-export-item:last')
            .clone()
            .appendTo(exportsList);

        newItem.find('.wpae-crsch-input, .wpae-crsch-input > option')
            .removeAttr('selected')
            .removeAttr('checked')
            .attr('name', function (index, currentvalue) {
                if (currentvalue) {
                    return currentvalue.replace(/^wpae_cron_scheduler_exports\[\d+\]/, 'wpae_cron_scheduler_exports[' + nextIndex + ']');
                }
            });

        // Field IDs contain the index too: else the labels of the new item would focus the fields of the copied one
        var withNextIndex = function (index, currentvalue) {
            return currentvalue.replace(/^wpae-crsch-\d+-/, 'wpae-crsch-' + nextIndex + '-');
        };

        newItem.find('[id]').attr('id', withNextIndex);
        newItem.find('label[for]').attr('for', withNextIndex);
    });

    // Remove export item
    $(document).on('click', '.js-wpae-crsch-remove-item', function (e) {
        e.preventDefault();

        var cloneItem = $('.wpae-crsch-export-item');

        $(this).closest(cloneItem).remove();
    });

    // Uncheck radios after focus on field
    $(document).on('focus', '.js-wpae-crsch-uncheck', function (e) {
        e.preventDefault();

        $('.wpae-crsch-next-run').removeAttr('checked');
    });
});