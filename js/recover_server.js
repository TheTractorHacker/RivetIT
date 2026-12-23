/*
 * admin/recover_server.php: draws docs/RECOVER_A_LOST_SERVER.md (the page's own repository file) with marked, with a copy button on every
 * block of commands. If anything here fails, the plain text stays.
 */
document.addEventListener('DOMContentLoaded', function () {   // marked is loaded deferred, further down the page
    'use strict';
    var source = document.getElementById('recover-source'), page = document.getElementById('recover-page');
    if (!source || !page || !window.marked) { return; }
    page.innerHTML = window.marked.parse(source.textContent);

    // A link to another file of the repository has no page here: say where the file is instead.
    Array.prototype.forEach.call(page.querySelectorAll('a[href]'), function (a) {
        var href = a.getAttribute('href');
        if (/^https?:\/\//.test(href) || href.charAt(0) === '#') { return; }
        a.replaceWith(document.createTextNode(a.textContent + ' (docs/' + href.split('#')[0] + ' in the RivetIT folder)'));
    });
    Array.prototype.forEach.call(page.querySelectorAll('table'), function (t) {
        t.classList.add('table', 'table-sm', 'table-bordered');
        var box = document.createElement('div');
        box.className = 'table-responsive';
        t.replaceWith(box);
        box.appendChild(t);
    });
    Array.prototype.forEach.call(page.querySelectorAll('pre'), function (pre) {
        var box = document.createElement('div'), button = document.createElement('button');
        box.className = 'recover-cmd';
        pre.replaceWith(box);
        button.type = 'button';
        button.className = 'btn btn-sm btn-light recover-copy';
        button.textContent = 'Copy';
        button.setAttribute('aria-label', 'Copy these commands');
        button.addEventListener('click', function () {
            var select = function () { window.getSelection().selectAllChildren(pre); button.textContent = 'Selected'; };
            if (!navigator.clipboard) { select(); return; }
            navigator.clipboard.writeText(pre.textContent.replace(/\n$/, '')).then(function () { button.textContent = 'Copied'; }, select);
            window.setTimeout(function () { button.textContent = 'Copy'; }, 2000);
        });
        box.appendChild(pre);
        box.appendChild(button);
    });
    source.hidden = true;
});
