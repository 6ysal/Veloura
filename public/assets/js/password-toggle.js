document.querySelectorAll("[data-password-toggle]").forEach((button) => {
    button.addEventListener("click", () => {
        const input = document.getElementById(button.getAttribute("aria-controls"));
        if (!input) return;

        const isVisible = input.type === "password";
        input.type = isVisible ? "text" : "password";
        button.setAttribute("aria-pressed", String(isVisible));
        button.setAttribute("aria-label", isVisible ? "Hide password" : "Show password");

        const eyeIcon = button.querySelector(".password-eye");
        const eyeOffIcon = button.querySelector(".password-eye-off");
        if (eyeIcon && eyeOffIcon) {
            eyeIcon.hidden = isVisible;
            eyeOffIcon.hidden = !isVisible;
        }
    });
});
