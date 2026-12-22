/*
 * Sign in / Create account forms: show-hide password, Caps Lock warning,
 * friendly inline validation before submit, and a busy state on the submit
 * button. The server still validates everything; without JS the forms work
 * as plain HTML forms.
 */

function fieldMessage(input, form) {
  var value = input.type === "checkbox" ? input.checked : input.value.trim();
  var label = input.id === "agree_terms" ? "" : (form.querySelector('label[for="' + input.id + '"]') || {}).textContent;

  if (input.required && !value) {
    if (input.type === "checkbox") {
      return "Please agree to the Terms of Service and Privacy Policy to continue.";
    }
    if (input.name === "password_confirmation") {
      return "Please type your password again to confirm it.";
    }
    return "Please enter your " + (label || "details").trim().toLowerCase() + ".";
  }
  if (input.type === "email" && value && !input.validity.valid) {
    return "Please enter a valid email address, like you@example.com.";
  }
  if (input.name === "password" && input.autocomplete === "new-password" && value.length < 8) {
    return "Your password needs at least 8 characters.";
  }
  if (input.name === "password_confirmation") {
    var password = form.querySelector('input[name="password"]');
    if (password && password.value !== input.value) {
      return "Passwords don't match. Please type the same password again.";
    }
  }
  return "";
}

function errorHolder(input) {
  return input.closest(".auth-field") || input.parentElement;
}

function showFieldError(input, message) {
  var holder = errorHolder(input);
  var errorId = input.id + "-error";
  var error = document.getElementById(errorId);
  var described = (input.getAttribute("aria-describedby") || "").split(/\s+/).filter(Boolean);

  if (!message) {
    input.classList.remove("is-invalid");
    input.removeAttribute("aria-invalid");
    var wrap = input.closest(".auth-password");
    if (wrap) wrap.classList.remove("is-invalid");
    if (error) error.remove();
    input.setAttribute("aria-describedby", described.filter(function (id) { return id !== errorId; }).join(" "));
    return;
  }

  if (!error) {
    error = document.createElement("div");
    error.id = errorId;
    error.className = "auth-error";
    holder.appendChild(error);
  }
  error.innerHTML = '<i class="bi bi-exclamation-circle" aria-hidden="true"></i> ';
  error.appendChild(document.createTextNode(message));

  input.classList.add("is-invalid");
  input.setAttribute("aria-invalid", "true");
  var passwordWrap = input.closest(".auth-password");
  if (passwordWrap) passwordWrap.classList.add("is-invalid");
  if (described.indexOf(errorId) === -1) described.push(errorId);
  input.setAttribute("aria-describedby", described.join(" "));
}

function initPasswordToggles(root) {
  root.querySelectorAll("[data-password-toggle]").forEach(function (button) {
    var input = document.getElementById(button.getAttribute("aria-controls"));
    if (!input) return;
    var icon = button.querySelector("i");

    button.addEventListener("click", function () {
      var show = input.type === "password";
      input.type = show ? "text" : "password";
      button.setAttribute("aria-pressed", show ? "true" : "false");
      button.setAttribute("aria-label", show ? "Hide password" : "Show password");
      if (icon) icon.className = show ? "bi bi-eye-slash" : "bi bi-eye";
    });
  });

  root.querySelectorAll("[data-password-input]").forEach(function (input) {
    var warning = errorHolder(input).querySelector("[data-caps-warning]");
    if (!warning) return;
    var update = function (event) {
      if (typeof event.getModifierState !== "function") return;
      warning.hidden = !event.getModifierState("CapsLock");
    };
    input.addEventListener("keydown", update);
    input.addEventListener("keyup", update);
    input.addEventListener("blur", function () { warning.hidden = true; });
  });
}

function initValidation(form) {
  var inputs = Array.prototype.slice.call(form.querySelectorAll("input[required]"));
  var submitted = false;

  inputs.forEach(function (input) {
    var recheck = function () {
      // Only re-check live once a field has been flagged, so people aren't
      // scolded while they are still typing for the first time.
      if (submitted || input.classList.contains("is-invalid")) {
        showFieldError(input, fieldMessage(input, form));
      }
    };
    input.addEventListener(input.type === "checkbox" ? "change" : "input", recheck);
    input.addEventListener("blur", function () {
      if (input.type !== "checkbox" && input.value.trim() !== "") {
        showFieldError(input, fieldMessage(input, form));
      }
    });
  });

  // Re-check the confirmation whenever the main password changes.
  var password = form.querySelector('input[name="password"]');
  var confirmation = form.querySelector('input[name="password_confirmation"]');
  if (password && confirmation) {
    password.addEventListener("input", function () {
      if (confirmation.value !== "" && (submitted || confirmation.classList.contains("is-invalid"))) {
        showFieldError(confirmation, fieldMessage(confirmation, form));
      }
    });
  }

  form.addEventListener("submit", function (event) {
    submitted = true;
    var firstInvalid = null;
    inputs.forEach(function (input) {
      var message = fieldMessage(input, form);
      showFieldError(input, message);
      if (message && !firstInvalid) firstInvalid = input;
    });

    if (firstInvalid) {
      event.preventDefault();
      firstInvalid.focus();
      return;
    }

    var button = form.querySelector(".auth-submit");
    if (button) {
      button.disabled = true;
      button.setAttribute("aria-busy", "true");
      button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>';
      button.appendChild(document.createTextNode(button.getAttribute("data-loading-text") || "Please wait…"));
    }
  });
}

document.addEventListener("DOMContentLoaded", function () {
  document.querySelectorAll("[data-auth-form]").forEach(function (form) {
    initPasswordToggles(form);
    initValidation(form);
  });
});

// Re-enable the button if the page is restored from the back/forward cache.
window.addEventListener("pageshow", function (event) {
  if (!event.persisted) return;
  if (document.querySelector("[data-auth-form] .auth-submit[aria-busy]")) {
    window.location.reload();
  }
});
