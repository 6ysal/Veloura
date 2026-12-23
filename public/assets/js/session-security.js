document.addEventListener("DOMContentLoaded", function () {
    const signOutForm = document.querySelector("[data-sign-out-all-devices]");
    const signOutDialog = document.querySelector("#sign-out-all-devices-dialog");
    const signOutCancel = signOutDialog?.querySelector("[data-dialog-cancel]");
    const signOutConfirm = signOutDialog?.querySelector("[data-dialog-confirm]");

    if (signOutForm && signOutDialog && signOutCancel && signOutConfirm && typeof signOutDialog.showModal === "function") {
        let signOutConfirmationAccepted = false;

        signOutForm.addEventListener("submit", function (event) {
            if (signOutConfirmationAccepted) {
                signOutConfirmationAccepted = false;
                return;
            }
            event.preventDefault();
            signOutDialog.showModal();
            signOutCancel.focus();
        });

        signOutCancel.addEventListener("click", function () {
            signOutDialog.close();
        });

        signOutConfirm.addEventListener("click", function () {
            signOutConfirmationAccepted = true;
        });

        signOutDialog.addEventListener("close", function () {
            signOutForm.querySelector("button[type='submit']")?.focus();
        });
    }

    const cancellationDialog = document.querySelector("#cancel-order-dialog");
    const cancellationDescription = cancellationDialog?.querySelector("#cancel-order-description");
    const keepOrderButton = cancellationDialog?.querySelector("[data-cancel-order-keep]");
    const confirmOrderButton = cancellationDialog?.querySelector("[data-cancel-order-confirm]");

    if (
        !cancellationDialog || !cancellationDescription || !keepOrderButton || !confirmOrderButton ||
        typeof cancellationDialog.showModal !== "function"
    ) {
        return;
    }

    let activeForm = null;
    let activeTrigger = null;

    document.querySelectorAll("form[data-cancel-order]").forEach((form) => {
        form.addEventListener("submit", function (event) {
            if (form.dataset.confirmed === "true") {
                return;
            }

            event.preventDefault();
            activeForm = form;
            activeTrigger = event.submitter || form.querySelector("button[type='submit']");
            const orderNumber = form.dataset.orderNumber || "";
            const refundAmount = Number(form.dataset.refundAmount || "0");
            const isUnpaidCod = form.dataset.paymentMethod === "cash_on_delivery"
                && form.dataset.paymentStatus === "pending";
            if (isUnpaidCod) {
                cancellationDescription.textContent = `Are you sure you want to cancel order #${orderNumber}? This Cash on Delivery order is unpaid; no payment refund is due.`;
            } else if (refundAmount > 0) {
                cancellationDescription.textContent = `Are you sure you want to cancel order #${orderNumber}? ${refundAmount.toFixed(2)} EGP will be refunded to your Store Credit.`;
            } else {
                cancellationDescription.textContent = `Are you sure you want to cancel order #${orderNumber}? No payment refund is due. This action cannot be undone.`;
            }
            confirmOrderButton.disabled = false;
            cancellationDialog.showModal();
            keepOrderButton.focus();
        });
    });

    keepOrderButton.addEventListener("click", function () {
        cancellationDialog.close();
    });

    confirmOrderButton.addEventListener("click", function () {
        if (!activeForm || confirmOrderButton.disabled) {
            return;
        }

        const confirmationInput = activeForm.querySelector("[name='cancel_confirmed']");
        if (!confirmationInput) {
            return;
        }
        confirmationInput.value = "1";
        activeForm.dataset.confirmed = "true";
        confirmOrderButton.disabled = true;
        activeForm.requestSubmit();
    });

    cancellationDialog.addEventListener("keydown", function (event) {
        if (event.key === "Enter" && event.target === cancellationDialog) {
            event.preventDefault();
        }
    });

    cancellationDialog.addEventListener("close", function () {
        activeTrigger?.focus();
        activeForm = null;
        activeTrigger = null;
    });
});
