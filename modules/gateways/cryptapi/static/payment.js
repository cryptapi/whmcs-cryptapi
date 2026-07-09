/**
 * CryptAPI payment panel behaviour for WHMCS invoices.
 *
 * Dependency-free port of the official WooCommerce plugin's payment.js:
 * polls the module's status endpoint, updates amounts/QR/history, drives the
 * progress steps and the conversion-rate countdown, and handles the QR
 * toggles and copy-to-clipboard buttons. WHMCS templates do not guarantee
 * jQuery is available when this file runs, so everything is vanilla JS.
 */
(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn);
        }
    }

    function show(el) {
        if (el) el.style.display = '';
    }

    function hide(el) {
        if (el) el.style.display = 'none';
    }

    function remove(el) {
        if (el && el.parentNode) el.parentNode.removeChild(el);
    }

    function copyToClipboard(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text);
            return;
        }
        var textarea = document.createElement('textarea');
        textarea.textContent = text;
        textarea.style.position = 'fixed';
        document.body.appendChild(textarea);
        textarea.select();
        try {
            document.execCommand('copy');
        } catch (ex) {
            // Clipboard unavailable; the value is still selectable on screen.
        }
        document.body.removeChild(textarea);
    }

    function formatTimer(seconds) {
        var pad = function (n) { return n.toString().padStart(2, '0'); };
        var hours = Math.floor(seconds / 3600),
            minutes = pad(Math.floor((seconds % 3600) / 60)),
            secs = pad(Math.floor(seconds % 60));
        return (hours > 0 ? pad(hours) + ':' : '') + minutes + ':' + secs;
    }

    ready(function () {
        // WHMCS injects the gateway's HTML into the invoice header's
        // half-width payment-button column; the panel/coin form needs the
        // full page width, so hop out to sit just below that header row.
        var ui = document.querySelector('.ca_invoice_ui');
        if (ui && ui.closest) {
            var headerRow = ui.closest('.row');
            if (headerRow && headerRow.parentNode) {
                headerRow.parentNode.insertBefore(ui, headerRow.nextSibling);
            }
        }

        var panel = document.querySelector('.ca_payment-panel[data-status-url]');

        // Copy buttons exist only inside the panel, but bind defensively.
        Array.prototype.forEach.call(document.querySelectorAll('.ca_copy'), function (button) {
            button.addEventListener('click', function () {
                copyToClipboard(button.getAttribute('data-tocopy') || '');
                var tip = button.querySelector('.ca_tooltip.tip');
                var success = button.querySelector('.ca_tooltip.success');
                show(success);
                hide(tip);
                setTimeout(function () {
                    hide(success);
                    show(tip);
                }, 5000);
            });
        });

        if (!panel) {
            return; // Coin-selection state: nothing to poll.
        }

        var statusUrl = panel.getAttribute('data-status-url');
        var refreshEnabled = panel.getAttribute('data-refresh-enabled') === '1';
        var isPaid = false;
        var reloadScheduled = false;
        var consecutiveErrors = 0;

        var qs = function (selector) { return panel.querySelector(selector); };

        // --- QR code with/without amount toggle -------------------------- //
        Array.prototype.forEach.call(panel.querySelectorAll('.ca_qrcode_btn'), function (button) {
            button.addEventListener('click', function () {
                Array.prototype.forEach.call(panel.querySelectorAll('.ca_qrcode_btn'), function (b) {
                    b.classList.remove('active');
                });
                button.classList.add('active');

                if (button.classList.contains('no_value')) {
                    show(qs('.ca_qrcode.no_value'));
                    hide(qs('.ca_qrcode.value'));
                } else {
                    show(qs('.ca_qrcode.value'));
                    hide(qs('.ca_qrcode.no_value'));
                }
            });
        });

        // --- Open / close the QR code area -------------------------------- //
        var showQr = qs('.ca_show_qr');
        if (showQr) {
            showQr.addEventListener('click', function (e) {
                e.preventDefault();
                var wrapper = qs('.ca_qrcode_wrapper');
                var openText = qs('.ca_show_qr_open');
                var closeText = qs('.ca_show_qr_close');

                if (showQr.classList.contains('active')) {
                    hide(wrapper);
                    showQr.classList.remove('active');
                    openText.classList.add('active');
                    closeText.classList.remove('active');
                } else {
                    show(wrapper);
                    showQr.classList.add('active');
                    openText.classList.remove('active');
                    closeText.classList.add('active');
                }
            });
        }

        // --- Conversion-rate countdown ------------------------------------ //
        // The display derives from an absolute deadline that every status
        // poll re-syncs against the server's remaining seconds, so drift and
        // background-tab throttling cannot desync it.
        if (refreshEnabled) {
            setInterval(function () {
                var span = qs('.ca_time_seconds_count');
                if (!span) return;

                var now = Math.floor(Date.now() / 1000);
                var deadline = parseInt(span.getAttribute('data-deadline'), 10);

                if (isNaN(deadline)) {
                    deadline = now + Math.max(0, parseInt(span.getAttribute('data-seconds'), 10) || 0);
                    span.setAttribute('data-deadline', deadline);
                }

                var remaining = Math.max(0, deadline - now);

                if (remaining <= 0) {
                    span.textContent = '00:00';
                } else if (remaining <= 30) {
                    span.textContent = span.getAttribute('data-soon');
                } else {
                    span.textContent = formatTimer(remaining);
                }
            }, 1000);
        }

        // --- Status polling ------------------------------------------------ //
        function applyStatus(data) {
            if (data.status === 'error') {
                consecutiveErrors++;
                return;
            }
            consecutiveErrors = 0;

            var waitingPayment = qs('.waiting_payment');
            var waitingNetwork = qs('.waiting_network');
            var paymentDone = qs('.payment_done');

            var value = qs('.ca_value');
            if (value) value.textContent = data.remaining;
            var fiatTotal = qs('.ca_fiat_total');
            if (fiatTotal) fiatTotal.textContent = data.fiat_remaining;
            var detailsCopy = qs('.ca_copy.ca_details_copy');
            if (detailsCopy) detailsCopy.setAttribute('data-tocopy', data.remaining);

            if (data.is_pending === 1) {
                if (waitingPayment) waitingPayment.classList.add('done');
                if (waitingNetwork) waitingNetwork.classList.add('done');
                remove(qs('.ca_loader'));
                setTimeout(function () {
                    hide(qs('.ca_payments_wrapper'));
                    show(qs('.ca_payment_processing'));
                }, 300);
            }

            if (data.is_paid) {
                if (waitingPayment) waitingPayment.classList.add('done');
                if (waitingNetwork) waitingNetwork.classList.add('done');
                if (paymentDone) paymentDone.classList.add('done');
                remove(qs('.ca_loader'));

                setTimeout(function () {
                    hide(qs('.ca_payments_wrapper'));
                    hide(qs('.ca_payment_processing'));
                    show(qs('.ca_payment_confirmed'));
                }, 300);

                isPaid = true;

                // Reload once so WHMCS re-renders the invoice as Paid.
                if (!reloadScheduled) {
                    reloadScheduled = true;
                    setTimeout(function () { window.location.reload(); }, 5000);
                }
            }

            if (data.qr_code_value) {
                var valueQr = qs('.ca_qrcode.value');
                if (valueQr) valueQr.setAttribute('src', 'data:image/png;base64,' + data.qr_code_value);
            }

            if (data.show_min_fee === 1) {
                show(qs('.ca_notification_remaining'));
            } else {
                hide(qs('.ca_notification_remaining'));
            }

            if (data.hide_refresh === 1) {
                hide(qs('.ca_time_refresh'));
            }

            if (data.remaining !== data.crypto_total) {
                var received = qs('.ca_notification_payment_received');
                show(received);
                remove(qs('.ca_switch_coin'));
                var amount = qs('.ca_notification_ammount');
                if (amount) {
                    amount.textContent = data.already_paid + ' ' + data.coin +
                        ' (' + data.already_paid_fiat + ' ' + data.fiat_symbol + ')';
                }
            }

            if (data.order_history) {
                var entries = Object.keys(data.order_history);
                var table = qs('.ca_history_fill');

                if (table && entries.length > 0 && table.rows.length < entries.length + 1) {
                    show(qs('.ca_history'));

                    while (table.rows.length > 1) {
                        table.deleteRow(1);
                    }

                    entries.forEach(function (key) {
                        var item = data.order_history[key];
                        var when = new Date(item.timestamp * 1000);
                        var lang = document.documentElement.lang || undefined;

                        var row = table.insertRow(-1);

                        var timeCell = row.insertCell(-1);
                        timeCell.textContent = when.toLocaleTimeString(lang);
                        var dateSpan = document.createElement('span');
                        dateSpan.className = 'ca_history_date';
                        dateSpan.textContent = when.toLocaleDateString(lang);
                        timeCell.appendChild(dateSpan);

                        row.insertCell(-1).textContent = item.value_paid + ' ' + data.coin;

                        var fiatCell = row.insertCell(-1);
                        var strong = document.createElement('strong');
                        strong.textContent = item.value_paid_fiat + ' ' + data.fiat_symbol;
                        fiatCell.appendChild(strong);
                    });
                }
            }

            if (refreshEnabled) {
                var span = qs('.ca_time_seconds_count');
                if (span) {
                    var counter = Math.max(0, parseInt(data.counter, 10) || 0);
                    span.setAttribute('data-deadline', Math.floor(Date.now() / 1000) + counter);
                }
            }
        }

        function poll() {
            if (isPaid || consecutiveErrors >= 10) {
                return;
            }

            fetch(statusUrl, { credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(applyStatus)
                .catch(function () { consecutiveErrors++; })
                .then(function () { setTimeout(poll, 5000); });
        }

        setTimeout(poll, 500);
    });
})();
