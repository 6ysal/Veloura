(() => {
    if (document.documentElement.dataset.velouraAdminBound === "true") return;
    document.documentElement.dataset.velouraAdminBound = "true";

    const sidebar = document.getElementById("adminSidebar");
    const scrim = document.querySelector(".sidebar-scrim");
    const openButton = document.querySelector("[data-sidebar-open]");
    const closeButton = document.querySelector("[data-sidebar-close]");
    const profileMenu = document.querySelector("[data-profile-menu]");

    const setSidebarOpen = (isOpen) => {
        if (!sidebar || !scrim) return;
        sidebar.classList.toggle("is-open", isOpen);
        scrim.classList.toggle("is-visible", isOpen);
        document.body.classList.toggle("admin-menu-open", isOpen);
    };

    openButton?.addEventListener("click", () => setSidebarOpen(true));
    closeButton?.addEventListener("click", () => setSidebarOpen(false));
    sidebar?.querySelectorAll("a").forEach((link) => {
        link.addEventListener("click", () => setSidebarOpen(false));
    });

    document.addEventListener("keydown", (event) => {
        if (event.key === "Escape") {
            setSidebarOpen(false);
            profileMenu?.removeAttribute("open");
        }
    });

    document.addEventListener("click", (event) => {
        if (profileMenu && !profileMenu.contains(event.target)) {
            profileMenu.removeAttribute("open");
        }
    });

    document.querySelectorAll("form[data-confirm]").forEach((form) => {
        form.addEventListener("submit", (event) => {
            const prompt = form.getAttribute("data-confirm");
            if (prompt && !window.confirm(prompt)) event.preventDefault();
        });
    });

    const cancelDialog = document.querySelector("[data-admin-cancel-dialog]");
    const cancelDescription = document.getElementById("admin-cancel-description");
    const keepOrderButton = document.querySelector("[data-admin-cancel-keep]");
    const confirmCancelButton = document.querySelector("[data-admin-cancel-confirm]");
    let activeCancelForm = null;
    let activeCancelTrigger = null;

    const closeCancelDialog = () => {
        if (cancelDialog?.open) cancelDialog.close();
    };

    cancelDialog?.addEventListener("close", () => {
        activeCancelTrigger?.focus();
        activeCancelForm = null;
        activeCancelTrigger = null;
        if (confirmCancelButton) confirmCancelButton.disabled = false;
        if (cancelDescription) cancelDescription.textContent = "";
    });

    keepOrderButton?.addEventListener("click", closeCancelDialog);

    confirmCancelButton?.addEventListener("click", () => {
        if (!activeCancelForm || confirmCancelButton.disabled) return;
        const confirmationField = activeCancelForm.querySelector("[name='cancel_confirmed']");
        if (!confirmationField) return;

        confirmationField.value = "1";
        activeCancelForm.dataset.cancellationConfirmed = "true";
        confirmCancelButton.disabled = true;
        activeCancelForm.requestSubmit();
        closeCancelDialog();
    });

    document.querySelectorAll("form[data-confirm-order-status]").forEach((form) => {
        form.addEventListener("submit", (event) => {
            const status = form.querySelector("[name='order_status']");
            if (status?.value !== "cancelled") return;
            if (form.dataset.cancellationConfirmed === "true") {
                delete form.dataset.cancellationConfirmed;
                return;
            }
            if (!cancelDialog || !cancelDescription || !keepOrderButton || !confirmCancelButton) return;

            event.preventDefault();
            activeCancelForm = form;
            activeCancelTrigger = event.submitter || form.querySelector("button[type='submit']");
            const orderNumber = form.dataset.orderNumber || "";
            const refundAmount = Number(form.dataset.refundAmount || "0");
            const isUnpaidCod = form.dataset.paymentMethod === "cash_on_delivery"
                && form.dataset.paymentStatus === "pending";

            if (isUnpaidCod) {
                cancelDescription.textContent = `Cancel order #${orderNumber}? This Cash on Delivery order is unpaid; no payment refund is due.`;
            } else if (refundAmount > 0) {
                cancelDescription.textContent = `Cancel order #${orderNumber}? ${refundAmount.toFixed(2)} EGP will be refunded to Store Credit.`;
            } else {
                cancelDescription.textContent = `Cancel order #${orderNumber}? No payment refund is due.`;
            }

            confirmCancelButton.disabled = false;
            cancelDialog.showModal();
            keepOrderButton.focus();
        });
    });

    document.querySelectorAll("[data-dismiss]").forEach((button) => {
        button.addEventListener("click", () => {
            button.closest(".flash-message")?.remove();
        });
    });

    document.querySelectorAll("[data-image-input]").forEach((input) => {
        input.addEventListener("change", () => {
            const file = input.files?.[0];
            const preview = input.closest("label")?.querySelector("[data-image-preview]");
            if (!preview) return;
            if (!file) {
                preview.hidden = true;
                preview.removeAttribute("src");
                return;
            }
            if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
                input.value = "";
                preview.hidden = true;
                window.alert("Choose a JPEG, PNG, or WebP image.");
                return;
            }
            preview.src = URL.createObjectURL(file);
            preview.hidden = false;
        });
    });
})();
