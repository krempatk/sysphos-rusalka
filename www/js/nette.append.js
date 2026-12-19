/**
 * Nette AJAX extension for appending content to a snippet instead of replacing it.
 *
 * To use, add `data-append="true"` to the snippet element.
 *
 * @author David Grudl, Jakub Mrozek
 */
$.nette.ext('append', {
    success: function (payload) {
        for (var id in payload.snippets) {
            var snippet = $('#' + id);
            if (snippet.data('append')) {
                snippet.append(payload.snippets[id]);
                delete payload.snippets[id]; // Prevent default replacement
            }
        }
    }
});