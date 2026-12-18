const egyptianMobileMessage = "Please enter a valid 11-digit Egyptian mobile number starting with 010, 011, 012 or 015.";
const egyptianMobilePattern = /^01[0125][0-9]{8}$/;

document.querySelectorAll("[data-egyptian-mobile]").forEach((input) => {
    const errorMessage = document.getElementById(input.getAttribute("aria-describedby"));

    const updateValidation = (showMessage) => {
        const emptyOptionalField = input.value === "" && !input.required;
        const isValid = emptyOptionalField || (
            input.value.length === 11 && egyptianMobilePattern.test(input.value)
        );

        input.setCustomValidity(isValid ? "" : egyptianMobileMessage);

        if (isValid) {
            input.removeAttribute("aria-invalid");
            if (errorMessage) errorMessage.textContent = "";
        } else if (showMessage) {
            input.setAttribute("aria-invalid", "true");
            if (errorMessage) errorMessage.textContent = egyptianMobileMessage;
        }
    };

    input.addEventListener("input", () => updateValidation(true));
    input.addEventListener("blur", () => updateValidation(true));
    input.addEventListener("invalid", () => updateValidation(true));
    updateValidation(false);
});
