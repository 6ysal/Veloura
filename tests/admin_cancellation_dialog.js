const assert = require("node:assert/strict");
const fs = require("node:fs");
const vm = require("node:vm");

class FakeElement {
    constructor() {
        this.listeners = new Map();
        this.dataset = {};
        this.focused = false;
        this.disabled = false;
        this.textContent = "";
        this.open = false;
    }

    addEventListener(type, listener) {
        const listeners = this.listeners.get(type) || [];
        listeners.push(listener);
        this.listeners.set(type, listeners);
    }

    dispatch(type, event = {}) {
        for (const listener of this.listeners.get(type) || []) listener(event);
    }

    focus() {
        this.focused = true;
    }
}

class FakeForm extends FakeElement {
    constructor(orderNumber, paymentMethod, paymentStatus, refundAmount, nextStatus = "cancelled") {
        super();
        this.dataset = { orderNumber, paymentMethod, paymentStatus, refundAmount };
        this.status = { value: nextStatus };
        this.confirmation = { value: "0" };
        this.submitButton = new FakeElement();
        this.submitCount = 0;
        this.submissionPrevented = null;
    }

    querySelector(selector) {
        if (selector === "[name='order_status']") return this.status;
        if (selector === "[name='cancel_confirmed']") return this.confirmation;
        if (selector === "button[type='submit']") return this.submitButton;
        return null;
    }

    requestSubmit() {
        this.submitCount++;
        let prevented = false;
        this.dispatch("submit", {
            submitter: null,
            preventDefault() { prevented = true; }
        });
        this.submissionPrevented = prevented;
    }

    submit(submitter = this.submitButton) {
        let prevented = false;
        this.dispatch("submit", {
            submitter,
            preventDefault() { prevented = true; }
        });
        return prevented;
    }
}

class FakeDialog extends FakeElement {
    showModal() {
        this.open = true;
        this.showCount = (this.showCount || 0) + 1;
    }

    close() {
        this.open = false;
        this.dispatch("close");
    }
}

const forms = [
    new FakeForm("94", "cash_on_delivery", "pending", "0.00"),
    new FakeForm("95", "store_credit", "paid", "300.00"),
    new FakeForm("96", "cash_on_delivery", "pending", "0.00", "processing")
];
const dialog = new FakeDialog();
const description = new FakeElement();
const keepButton = new FakeElement();
const confirmButton = new FakeElement();
const document = {
    documentElement: { dataset: {} },
    body: { classList: { toggle() {} } },
    getElementById(id) {
        if (id === "adminSidebar") return null;
        if (id === "admin-cancel-description") return description;
        return null;
    },
    querySelector(selector) {
        if (selector === "[data-profile-menu]") return null;
        if (selector === "[data-admin-cancel-dialog]") return dialog;
        if (selector === "[data-admin-cancel-keep]") return keepButton;
        if (selector === "[data-admin-cancel-confirm]") return confirmButton;
        return null;
    },
    querySelectorAll(selector) {
        if (selector === "form[data-confirm-order-status]") return forms;
        return [];
    },
    addEventListener() {}
};

const source = fs.readFileSync("public/assets/js/admin.js", "utf8");
const context = vm.createContext({ document, window: {} });
vm.runInContext(source, context);
vm.runInContext(source, context);
assert.equal(forms[0].listeners.get("submit").length, 1, "script binding stays one-time");

assert.equal(forms[2].submit(), false, "unrelated status transition does not open a confirmation");
assert.equal(dialog.showCount || 0, 0, "unrelated transition does not prompt");

assert.equal(forms[0].submit(), true, "cancelled COD submit is held for confirmation");
assert.equal(dialog.open, true);
assert.equal(keepButton.focused, true, "Keep Order receives safe initial focus");
assert.match(description.textContent, /order #94/);
assert.match(description.textContent, /unpaid; no payment refund is due/);
keepButton.dispatch("click");
assert.equal(forms[0].submitCount, 0, "Keep Order does not submit");
assert.equal(forms[0].submitButton.focused, true, "focus returns to the triggering button");
assert.equal(description.textContent, "", "closed dialog clears stale order text");

assert.equal(forms[1].submit(), true);
assert.match(description.textContent, /order #95/);
assert.match(description.textContent, /300\.00 EGP will be refunded/);
confirmButton.dispatch("click");
assert.equal(forms[1].submitCount, 1, "confirmed order submits once");
assert.equal(forms[1].confirmation.value, "1");
assert.equal(forms[1].submissionPrevented, false, "confirmed resubmission passes the one-shot guard");
assert.equal(forms[1].submitButton.focused, true, "focus returns after confirmation closes");

console.log("PASS admin cancellation dialog unit tests: 12 assertions");
