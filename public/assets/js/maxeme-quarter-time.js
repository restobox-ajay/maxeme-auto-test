/*
 * MA-049: a simpler time picker. An <input type="datetime-local" data-quarter-time> becomes a date box,
 * an hour list (9 AM to 6 PM) and a minute list (00, 15, 30, 45). The original input stays (hidden) and
 * keeps the form's name and value ("YYYY-MM-DDTHH:MM"), so the server and the page's other scripts see
 * no change. A saved time outside those choices stays selectable, so nothing is lost on Save.
 * MxQuarterTime.enhance(root) does the same for rows added later.
 */
(function () {
    'use strict';

    var FIRST_HOUR = 9, LAST_HOUR = 18, MINUTES = ['00', '15', '30', '45'];

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function hourLabel(h) { return (h % 12 === 0 ? 12 : h % 12) + ' ' + (h < 12 ? 'AM' : 'PM'); }
    function option(value, label) { var o = document.createElement('option'); o.value = value; o.textContent = label; return o; }

    function enhanceOne(input) {
        if (input.hasAttribute('data-quarter-time-ready')) { return; }
        input.setAttribute('data-quarter-time-ready', '');
        var match = /^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})/.exec(input.value || '');
        var label = input.getAttribute('aria-label') || 'Time';

        var wrap = document.createElement('span');
        wrap.className = 'mx-quarter-time';
        var date = document.createElement('input');
        date.type = 'date';
        date.setAttribute('aria-label', label + ': date');
        var hour = document.createElement('select');
        hour.setAttribute('aria-label', label + ': hour');
        var minute = document.createElement('select');
        minute.setAttribute('aria-label', label + ': minutes');

        hour.appendChild(option('', 'Hour'));
        for (var h = FIRST_HOUR; h <= LAST_HOUR; h++) { hour.appendChild(option(pad(h), hourLabel(h))); }
        MINUTES.forEach(function (m) { minute.appendChild(option(m, ':' + m)); });

        if (match) {
            date.value = match[1];
            if (!hour.querySelector('option[value="' + match[2] + '"]')) { hour.appendChild(option(match[2], hourLabel(parseInt(match[2], 10)))); }
            if (MINUTES.indexOf(match[3]) === -1) { minute.appendChild(option(match[3], ':' + match[3])); }
            hour.value = match[2];
            minute.value = match[3];
        }
        if (input.classList.contains('is-invalid')) { [date, hour, minute].forEach(function (el) { el.classList.add('is-invalid'); }); }
        if (input.disabled || input.readOnly) { [date, hour, minute].forEach(function (el) { el.disabled = true; }); }

        function sync() {
            input.value = date.value && hour.value ? date.value + 'T' + hour.value + ':' + (minute.value || '00') : '';
        }
        [date, hour, minute].forEach(function (el) {
            el.addEventListener('input', sync);
            el.addEventListener('change', sync);
        });

        wrap.appendChild(date);
        wrap.appendChild(hour);
        wrap.appendChild(minute);
        input.type = 'hidden';
        input.parentNode.insertBefore(wrap, input.nextSibling);
        input.focus = function () { date.focus(); };
    }

    function enhance(root) {
        Array.prototype.forEach.call((root || document).querySelectorAll('input[data-quarter-time]'), enhanceOne);
    }

    window.MxQuarterTime = { enhance: enhance };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { enhance(document); });
    } else {
        enhance(document);
    }
})();
