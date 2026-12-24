/*
 * The repair order page: the Customer search (or a new customer), the customer's vehicles (or a new
 * one), appointments, services (picking one loads its default price and lines, all editable),
 * custom fees and discounts, and the live totals.
 *
 * The totals shown here are for the person typing; the server recalculates them on save
 * (App\Maxeme\Accounting\RepairOrderCalculator), in the same way.
 */
(function () {
    'use strict';

    var form = document.getElementById('repair-order-form');
    if (!form) { return; }

    var $ = function (selector, scope) { return (scope || document).querySelector(selector); };
    var $$ = function (selector, scope) { return Array.prototype.slice.call((scope || document).querySelectorAll(selector)); };

    function cents(value) { var n = parseFloat(value); return isNaN(n) ? 0 : Math.round(n * 100); }
    function money(c) { return (c / 100).toFixed(2); }

    /* A row from a <template>, its placeholders filled in. */
    function fromTemplate(id, holderTag, replacements) {
        var html = document.getElementById(id).innerHTML;
        Object.keys(replacements).forEach(function (key) { html = html.split(key).join(replacements[key]); });
        var holder = document.createElement(holderTag);
        holder.innerHTML = html.trim();
        return holder.firstElementChild;
    }

    /* The next index of a growing list (data-next on its container). */
    function nextIndex(container) {
        var index = parseInt(container.getAttribute('data-next'), 10) || 0;
        container.setAttribute('data-next', String(index + 1));
        return String(index);
    }

    /* Removing something with anything typed in it asks first. */
    function removeAfterConfirm(element, name, done) {
        // MA-055: a blank service slot deletes without asking. Its Qty starts at 1 (and a part line's
        // too), so a quantity alone does not count as something typed in.
        var filled = $$('input:not([type=hidden]), textarea', element).some(function (field) {
            var value = field.value.trim();
            if (field.matches('.job-quantity, .line-quantity')) { return value !== '' && value !== '1'; }
            return value !== '';
        });
        var remove = function () { element.remove(); if (done) { done(); } };
        if (!filled) { remove(); return; }
        window.WC.confirm('Delete Confirmation', 'Delete ', name, '?', remove);
    }

    /* ── Totals ───────────────────────────────────────────────────────────── */
    /* This repair order's own rates, typed in the Totals box (mockup 55f432c). */
    function rate(id, fallback) {
        var input = document.getElementById(id), value = input ? parseInt(input.value, 10) : NaN;
        return value >= 0 && value <= 100 ? value : fallback;
    }
    var defaultGst = parseInt(form.getAttribute('data-gst-rate'), 10) || 0;
    var defaultPst = parseInt(form.getAttribute('data-pst-rate'), 10) || 0;

    /* Per-line taxes (App\Maxeme\Accounting\LineTax): a service by its service's Tax Class, a labour or
       govt fee line by its item's, a part both, a sublet or discount line by its service's. The
       form's data-tax-map lists the catalogue items not taxed both. */
    var taxMap = JSON.parse(form.getAttribute('data-tax-map') || '{}');
    var BOTH = { gst: true, pst: true };
    function taxOf(kind, id) { return (taxMap[kind] || {})[id] || BOTH; }

    function calculate() {
        var subtotal = 0, gstBase = 0, pstBase = 0;
        function add(amount, tax) {
            subtotal += amount;
            if (tax.gst) { gstBase += amount; }
            if (tax.pst) { pstBase += amount; }
        }
        $$('#ro-jobs [data-job]').forEach(function (job) {
            /* QA #46: a declined service is not charged. */
            if (job.classList.contains('is-declined')) { return; }
            var serviceTax = taxOf('service', $('.job-service-id', job).value);
            /* QA #16: qty × price per unit; a blank qty is 1. */
            var qtyBox = $('.job-quantity', job);
            var qty = qtyBox && qtyBox.value.trim() !== '' ? (parseFloat(qtyBox.value) || 0) : 1;
            add(Math.round(qty * cents($('.job-price', job).value)), serviceTax);
            $$('.mx-lines-body tr', job).forEach(function (row) {
                if ($('.line-charge-through', row).value === '1') {
                    var type = $('.line-type', row).value;
                    var itemId = $('.line-item-id', row).value;
                    var tax = type === 'labour' || type === 'govt_fee' ? taxOf(type, itemId) : (type === 'part' ? taxOf('part', itemId) : serviceTax);
                    add(Math.round((parseFloat($('.line-quantity', row).value) || 0) * cents($('.line-price', row).value)), tax);
                }
            });
        });
        /* App\Maxeme\Accounting\RepairOrderCalculator: discounts never more than subtotal + fees, a discount only reduces a tax base that exists; negative lines tax negative (#632). */
        var fees = 0, discounts = 0;
        $$('#ro-charge-body tr').forEach(function (row) {
            var amount = Math.abs(cents($('.charge-amount', row).value));
            if ($('.charge-kind', row).value === 'discount') { discounts += amount; } else { fees += amount; }
        });
        var discount = Math.min(discounts, Math.max(0, subtotal + fees));
        var charges = fees - discount;
        var taxable = subtotal + charges;
        var gstRate = rate('ro-gst-rate', defaultGst), pstRate = rate('ro-pst-rate', defaultPst);
        var taxBase = function (lines) { return lines < 0 ? lines + charges : Math.max(0, lines + charges); };
        var roundAway = function (x) { return x < 0 ? -Math.round(-x) : Math.round(x); };
        var gst = roundAway(taxBase(gstBase) * gstRate / 100);
        var pst = roundAway(taxBase(pstBase) * pstRate / 100);
        var warn = $('#ro-charge-warn');
        if (warn) {
            var over = discount < discounts;
            warn.hidden = !over;
            warn.textContent = over ? 'The discounts are more than the subtotal plus fees ($' + money(Math.max(0, subtotal + fees)) + "): a discount can't take the total below zero." : '';
        }

        $('#ro-items').textContent = money(subtotal);
        $('#ro-subtotal').textContent = money(taxable);
        $('#ro-gst').textContent = money(gst);
        $('#ro-pst').textContent = money(pst);
        $('#ro-total').textContent = money(taxable + gst + pst);
    }

    form.addEventListener('input', calculate);
    form.addEventListener('change', calculate);
    document.addEventListener('mx:lines-changed', calculate);

    /* ── Customer and vehicle ──────────────────────────────────────────────── */
    var clientId = $('#ro-client-id');
    var clientSearch = $('#ro-client-search');
    var clientInfo = $('#ro-client-info');
    var newClient = $('#ro-new-client');
    var toggle = $('#ro-client-toggle');
    var vehicle = $('#ro-vehicle');
    var newVehicle = $('#ro-new-vehicle');
    // MA-027: the chosen customer's notes (server-rendered; none for a new customer).
    var clientNotes = $('#ro-client-notes');
    function setNotes(html) {
        if (!clientNotes) { return; }
        clientNotes.innerHTML = html || '';
        clientNotes.hidden = !html;
    }

    function setVehicles(vehicles, placeholder) {
        var keepNew = vehicle.querySelector('option[value="new"]');
        vehicle.innerHTML = '';
        var none = document.createElement('option');
        none.value = '';
        none.textContent = placeholder;
        vehicle.appendChild(none);
        vehicles.forEach(function (option) {
            var element = document.createElement('option');
            element.value = option.id;
            element.textContent = option.label;
            element.setAttribute('data-mileage', option.mileage || '');
            element.setAttribute('data-mileage-unit', option.mileageUnit || '');
            vehicle.appendChild(element);
        });
        vehicle.appendChild(keepNew);
        vehicle.value = vehicles.length === 1 ? String(vehicles[0].id) : '';
        newVehicle.hidden = true;
        fillMileage();
    }

    /* MA-054: the Odometer starts empty (the last visit's reading was printed on the new work order as if
       it were today's). The chosen vehicle's last reading on file shows greyed in the box as a hint,
       "Last: 165265 KM", and its unit is picked; type today's reading over it. */
    var mileage = form.querySelector('input[name="mileage"]');
    var mileageUnit = form.querySelector('select[name="mileage_unit"]');
    function fillMileage() {
        if (!mileage || form.hasAttribute('data-locked')) { return; }
        var picked = vehicle.options[vehicle.selectedIndex];
        var onFile = picked ? (picked.getAttribute('data-mileage') || '').trim() : '';
        var unit = picked ? picked.getAttribute('data-mileage-unit') : '';
        mileage.placeholder = onFile ? 'Last: ' + onFile + (/^[0-9,. ]+$/.test(onFile) ? ' ' + (unit === 'miles' ? 'MILES' : 'KM') : '') : 'Mileage';
        if (mileage.value.trim() === '' && mileageUnit && unit && form.hasAttribute('data-new')) { mileageUnit.value = unit; }
    }

    /* The pickup address: the chosen customer's address book, none by default (mockup a38e7a2). */
    var pickup = $('#ro-pickup');
    function setAddresses(addresses) {
        if (!pickup) { return; }
        pickup.innerHTML = '<option value="">— none —</option>';
        addresses.forEach(function (address) {
            var element = document.createElement('option');
            element.value = address.id;
            element.textContent = address.label;
            pickup.appendChild(element);
        });
    }

    function showInfo(item) {
        clientInfo.innerHTML = '';
        [item.label].concat((item.phones || []).map(function (phone) { return phone; }), item.email ? [item.email] : [])
            .forEach(function (text) { var line = document.createElement('div'); line.textContent = text; clientInfo.appendChild(line); });
        clientInfo.hidden = false;
    }

    window.MxAutocomplete.attach(form, '#ro-client-search', {
        empty: 'No matching customers. Use "+ New customer".',
        url: function (input, term) { return term === '' ? null : form.getAttribute('data-clients-url') + '?' + new URLSearchParams({ q: term }); },
        pick: function (input, item) {
            input.value = item.label;
            clientId.value = item.value;
            showInfo(item);
            setVehicles(item.vehicles || [], '(none)');
            setAddresses(item.addresses || []);
            setNotes(item.notesHtml);
        }
    });

    /* Typing over the chosen customer un-chooses them. */
    clientSearch.addEventListener('input', function () {
        clientId.value = '';
        clientInfo.hidden = true;
        setVehicles([], 'Choose the customer first');
        setAddresses([]);
        setNotes('');
    });

    // Not there without People Edit (spec §17).
    if (toggle) toggle.addEventListener('click', function () {
        var typingNew = clientId.value !== 'new';
        clientId.value = typingNew ? 'new' : '';
        clientSearch.hidden = typingNew;
        clientSearch.value = '';
        clientInfo.hidden = true;
        newClient.hidden = !typingNew;
        toggle.textContent = toggle.getAttribute(typingNew ? 'data-search-label' : 'data-new-label');
        setVehicles([], typingNew ? '(none)' : 'Choose the customer first');
        setAddresses([]);
        setNotes('');
        if (typingNew) {
            // A new customer has no vehicles yet: offer the new vehicle straight away.
            vehicle.value = 'new';
            newVehicle.hidden = false;
            $('input', newClient).focus();
        } else {
            clientSearch.focus();
        }
    });

    vehicle.addEventListener('change', function () { newVehicle.hidden = vehicle.value !== 'new'; fillMileage(); });
    fillMileage();

    /* ── Appointments ──────────────────────────────────────────────────────── */
    var appointments = $('#ro-appointment-body');
    var addAppointment = $('#ro-appointment-add');
    // Not there on a locked (paid) repair order (QA #13 / #35).
    if (addAppointment) addAppointment.addEventListener('click', function () {
        var row = fromTemplate('ro-appointment-template', 'tbody', { '__APPT__': nextIndex(appointments), '__NUMBER__': String(appointments.rows.length + 1) });
        appointments.appendChild(row);
        // MA-049: the date / hour / minute picker; focus() on the hidden time moves to its date box.
        if (window.MxQuarterTime) { window.MxQuarterTime.enhance(row); }
        $('.appt-start', row).focus();
    });
    appointments.addEventListener('click', function (event) {
        if (event.target.closest('.appointment-remove')) { event.target.closest('tr').remove(); }
    });
    /* "ends 5:00 PM" under the duration: the typed start plus the hours (mockup 2371126). */
    function showEnd(row) {
        var start = row.querySelector('.appt-start'), hours = row.querySelector('.appt-duration'), out = row.querySelector('.appt-ends');
        if (!start || !hours || !out) { return; }
        var h = parseFloat(hours.value);
        if (!start.value || !(h > 0)) { out.textContent = ''; return; }
        var from = new Date(start.value), to = new Date(from.getTime() + h * 3600000);
        out.textContent = 'ends ' + (from.toDateString() === to.toDateString() ? '' : to.toLocaleDateString('en-US', { month: 'numeric', day: 'numeric' }) + ' ')
            + to.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }
    appointments.addEventListener('input', function (event) {
        var row = event.target.closest('tr');
        if (row) { showEnd(row); }
    });
    Array.prototype.forEach.call(appointments.rows, showEnd);

    /* ── Services ──────────────────────────────────────────────────────────── */
    var jobs = $('#ro-jobs');

    function renumberJobs() {
        $$('[data-job]', jobs).forEach(function (job, i) { $('.mx-job-number', job).textContent = (i + 1) + '.'; });
        $('#ro-jobs-empty').hidden = jobs.querySelector('[data-job]') !== null;
    }

    $('#ro-job-add').addEventListener('click', function () {
        var job = fromTemplate('ro-job-template', 'div', { '__JOB__': nextIndex(jobs) });
        jobs.appendChild(job);
        renumberJobs();
        $('.job-name', job).focus();
    });

    /* QA #46: Declined / Undo. The service stays on the page, greyed and left out of the totals, until Save. */
    function setDeclined(job, declined) {
        job.classList.toggle('is-declined', declined);
        $('.job-declined', job).value = declined ? '1' : '0';
        $('.mx-job-declined-note', job).hidden = !declined;
        calculate();
    }
    jobs.addEventListener('click', function (event) {
        var job = event.target.closest('[data-job]');
        if (event.target.closest('.job-decline')) {
            window.WC.confirm('Declined work', 'Mark ', $('.job-name', job).value || 'this service', ' as declined by the customer? On Save it leaves this repair order (not charged) and is kept under Declined work, to add back to this or a later repair order.', function () { setDeclined(job, true); });
        } else if (event.target.closest('.job-undecline')) {
            setDeclined(job, false);
        }
    });

    jobs.addEventListener('click', function (event) {
        if (!event.target.closest('.job-remove')) { return; }
        var job = event.target.closest('[data-job]');
        removeAfterConfirm(job, $('.job-name', job).value || 'this service', function () { renumberJobs(); calculate(); });
    });

    /* Typing a name of its own makes it a service of its own: no catalogue service, no category. */
    jobs.addEventListener('input', function (event) {
        if (!event.target.matches('.job-name')) { return; }
        var job = event.target.closest('[data-job]');
        $('.job-service-id', job).value = '';
        $('.job-category-value', job).value = '';
        $('.mx-job-category', job).textContent = '';
    });

    window.MxAutocomplete.attach(jobs, '.job-name', {
        empty: 'No matching services; the name typed is kept as it is.',
        url: function (input, term) { return form.getAttribute('data-services-url') + '?' + new URLSearchParams({ q: term }); },
        pick: function (input, item) {
            var job = input.closest('[data-job]');
            input.value = item.label;
            $('.job-service-id', job).value = item.value;
            $('.job-category-value', job).value = item.category || '';
            $('.mx-job-category', job).textContent = item.category ? 'Cat: ' + item.category : '';
            $('.job-price', job).value = item.price === null ? '' : parseFloat(item.price).toFixed(2);
            // The service's lines replace the ones there, ready to edit.
            var editor = $('.mx-lines-editor', job);
            $('.mx-lines-body', editor).innerHTML = '';
            (item.lines || []).forEach(function (line) { window.MxServiceLines.add(editor, line); });
            if (!(item.lines || []).length) { $('.mx-lines-empty', editor).hidden = false; }
            calculate();
        }
    });

    /* ── Custom fees and discounts ─────────────────────────────────────────── */
    var charges = $('#ro-charge-body');
    $('#ro-charge-add').addEventListener('click', function () {
        var row = fromTemplate('ro-charge-template', 'tbody', { '__CHARGE__': nextIndex(charges) });
        charges.appendChild(row);
        $('.charge-label', row).focus();
    });
    charges.addEventListener('click', function (event) {
        if (!event.target.closest('.charge-remove')) { return; }
        var row = event.target.closest('tr');
        removeAfterConfirm(row, $('.charge-label', row).value || 'this line', calculate);
    });

    renumberJobs();
    calculate();

    /* QA #27: checking in an appointment on an earlier day than it is booked for asks first. */
    var now = new Date();
    var today = now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);
    $$('.js-post-action[data-day]').forEach(function (button) {
        var day = button.getAttribute('data-day');
        if (day && day > today) {
            var part = day.split('-');
            button.setAttribute('data-confirm-title', 'Check in early?');
            button.setAttribute('data-confirm-before', 'This appointment is booked for ');
            button.setAttribute('data-item', part[1] + '/' + part[2] + '/' + part[0]);
            button.setAttribute('data-confirm-after', ', not today. Check the vehicle in now?');
        }
    });

    /* Paid, so locked (mockup ee7a843): every field read-only; notes are saved outside this form. */
    if (form.hasAttribute('data-locked')) {
        Array.prototype.forEach.call(form.elements, function (element) { element.disabled = true; });
    }

    /* MA-029: Save reloads the page, which opened at the top; come back to where the user was. The
       scroll offset is kept for one page load only (and at most a minute). It is not restored when the
       page has something to read at the top: an error, the "move it anyway" question or the
       "Issue the invoice now?" offer. A new repair order's Save lands on its edit page, which counts. */
    var SCROLL_KEY = 'maxemeRoScroll';
    try {
        var saved = JSON.parse(window.sessionStorage.getItem(SCROLL_KEY) || 'null');
        window.sessionStorage.removeItem(SCROLL_KEY);
        var samePage = saved && (saved.path === location.pathname || (saved.isNew && /\/repair-orders\/\d+\/edit$/.test(location.pathname)));
        var readTop = form.querySelector('.alert.error, #ro-confirm-move') || document.getElementById('ro-offer-invoice');
        if (samePage && !readTop && Date.now() - saved.at < 60000) {
            if ('scrollRestoration' in history) { history.scrollRestoration = 'manual'; }
            var restore = function () { window.scrollTo(0, saved.y); };
            restore();
            window.addEventListener('load', restore);
        }
    } catch (e) { /* no sessionStorage: the page opens at the top, as before */ }
    form.addEventListener('submit', function () {
        try {
            window.sessionStorage.setItem(SCROLL_KEY, JSON.stringify({ path: location.pathname, isNew: form.hasAttribute('data-new'), y: window.scrollY, at: Date.now() }));
        } catch (e) { /* ignore */ }
    });
}());
