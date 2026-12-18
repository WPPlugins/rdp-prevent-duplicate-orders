/* global jQuery, rdpdoCheckout */
(function ($) {
    'use strict';

    function revealConfirmation() {
        var confirmation = document.getElementById('rdpdo-confirm-wrapper');
        if (confirmation && document.querySelector('.rdpdo-duplicate-notice')) {
            confirmation.hidden = false;
        }
    }

    $(function () {
        revealConfirmation();
        $(document.body).on('checkout_error updated_checkout', revealConfirmation);

        // The notice can be inserted or replaced by the checkout AJAX response.
        $(document.body).on('click', '#rdpdo-resend-btn', async function () {
            var button = this;
            if (button.disabled) {
                return;
            }

            var feedback = button.closest('.rdpdo-resend').querySelector('#rdpdo-resend-msg');
            var originalLabel = button.textContent;
            button.disabled = true;
            button.textContent = rdpdoCheckout.sending;
            feedback.textContent = '';
            feedback.classList.remove('rdpdo-resend-success', 'rdpdo-resend-error');

            var form = new FormData();
            form.append('action', 'rdpdo_resend_email');
            form.append('nonce', button.dataset.nonce);
            form.append('order_id', button.dataset.orderId);

            function showError(message) {
                button.disabled = false;
                button.textContent = originalLabel;
                feedback.classList.add('rdpdo-resend-error');
                feedback.textContent = message;
            }

            try {
                var response = await fetch(button.dataset.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: form
                });
                var result = await response.json();

                if (result.success) {
                    button.textContent = rdpdoCheckout.sent;
                    button.classList.add('rdpdo-resend-success');
                    feedback.classList.add('rdpdo-resend-success');
                    feedback.textContent = rdpdoCheckout.inbox;
                } else {
                    showError(typeof result.data === 'string' && result.data ? result.data : rdpdoCheckout.error);
                }
            } catch (error) {
                showError(rdpdoCheckout.network);
            }
        });
    });
})(jQuery);
