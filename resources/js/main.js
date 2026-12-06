/* Shobley UI Prototype — shared interactions (no backend, mock data only) */

document.addEventListener("DOMContentLoaded", function () {
  // Admin sidebar toggle (mobile)
  var sidebarToggle = document.querySelector("[data-toggle='admin-sidebar']");
  var adminSidebar = document.querySelector(".admin-sidebar");
  if (sidebarToggle && adminSidebar) {
    sidebarToggle.addEventListener("click", function () {
      adminSidebar.classList.toggle("show");
    });
  }

  // Admin dark/light theme toggle (persisted in localStorage; see the
  // anti-FOUC inline script in layouts/admin.blade.php that applies it
  // before first paint)
  var themeToggle = document.getElementById("theme-toggle");
  if (themeToggle) {
    var themeIcon = themeToggle.querySelector("i");
    var syncThemeIcon = function () {
      var isDark = document.documentElement.getAttribute("data-theme") === "dark";
      themeIcon.className = isDark ? "bi bi-sun" : "bi bi-moon-stars";
    };
    syncThemeIcon();
    themeToggle.addEventListener("click", function () {
      var next = document.documentElement.getAttribute("data-theme") === "dark" ? "light" : "dark";
      try { localStorage.setItem("admin-theme", next); } catch (e) {}
      document.documentElement.setAttribute("data-theme", next);
      location.reload();
    });
  }

  // Homepage category carousel — prev/next arrows scroll the card track,
  // and hide themselves once there's nothing left to scroll toward.
  document.querySelectorAll("[data-carousel]").forEach(function (carousel) {
    var track = carousel.querySelector("[data-carousel-track]");
    var prev = carousel.querySelector("[data-carousel-prev]");
    var next = carousel.querySelector("[data-carousel-next]");
    if (!track || !prev || !next) return;

    var scrollByCard = function (direction) {
      var card = track.querySelector(".category-card");
      var step = card ? card.getBoundingClientRect().width + 16 : track.clientWidth * 0.8;
      track.scrollBy({ left: direction * step, behavior: "smooth" });
    };
    prev.addEventListener("click", function () { scrollByCard(-1); });
    next.addEventListener("click", function () { scrollByCard(1); });

    // Left/right arrow keys move one card at a time once the track has focus
    // (e.g. after tabbing to a card), matching standard carousel behavior.
    track.addEventListener("keydown", function (e) {
      if (e.key === "ArrowRight") { e.preventDefault(); scrollByCard(1); }
      if (e.key === "ArrowLeft") { e.preventDefault(); scrollByCard(-1); }
    });

    var syncArrows = function () {
      var maxScroll = track.scrollWidth - track.clientWidth;
      var atStart = track.scrollLeft <= 1;
      var atEnd = track.scrollLeft >= maxScroll - 1;
      carousel.classList.toggle("has-overflow", maxScroll > 1);
      carousel.classList.toggle("can-scroll-left", !atStart);
      carousel.classList.toggle("can-scroll-right", !atEnd && maxScroll > 1);
      prev.disabled = atStart;
      next.disabled = atEnd;
    };
    syncArrows();
    track.addEventListener("scroll", syncArrows, { passive: true });
    window.addEventListener("resize", syncArrows);
  });

  // Desktop category mega-nav — the link row scrolls horizontally (see
  // theme.css), so dropdown panels are position: fixed and placed here
  // instead of relying on CSS top/left relative to the scrolled item.
  var megaNavList = document.querySelector(".mega-nav__list");
  if (megaNavList) {
    megaNavList.querySelectorAll(".mega-nav__item").forEach(function (item) {
      var panel = item.querySelector(".mega-nav__panel");
      if (!panel) return;
      item.addEventListener("mouseenter", function () {
        var rect = item.getBoundingClientRect();
        var maxLeft = window.innerWidth - panel.offsetWidth - 16;
        panel.style.top = rect.bottom + "px";
        panel.style.left = Math.max(16, Math.min(rect.left, maxLeft)) + "px";
      });
    });
  }

  // Back-to-top button
  var backToTop = document.querySelector("[data-action='back-to-top']");
  if (backToTop) {
    backToTop.addEventListener("click", function () {
      window.scrollTo({ top: 0, behavior: "smooth" });
    });
  }

  // Mock "Add to Cart" — bumps the header cart badge, no real cart logic yet
  document.querySelectorAll("[data-action='mock-add-to-cart']").forEach(function (btn) {
    btn.addEventListener("click", function (e) {
      e.preventDefault();
      var badge = document.querySelector(".cart-badge");
      if (badge) {
        var count = parseInt(badge.textContent || "0", 10) + 1;
        badge.textContent = count;
      }
      var original = btn.innerHTML;
      btn.innerHTML = "Added ✓";
      btn.disabled = true;
      setTimeout(function () {
        btn.innerHTML = original;
        btn.disabled = false;
      }, 900);
    });
  });

  // Variant swatches (color/size) — toggles .active within the same group
  document.querySelectorAll("[data-swatch-group]").forEach(function (group) {
    group.querySelectorAll(".swatch-option").forEach(function (opt) {
      opt.addEventListener("click", function () {
        group.querySelectorAll(".swatch-option").forEach(function (o) {
          o.classList.remove("active");
          if (o.hasAttribute("aria-pressed")) o.setAttribute("aria-pressed", "false");
        });
        opt.classList.add("active");
        if (opt.hasAttribute("aria-pressed")) opt.setAttribute("aria-pressed", "true");
      });
    });
  });

  // Quantity stepper ([data-qty-input] with [data-action="qty-decrease"/"qty-increase"] buttons)
  document.querySelectorAll("[data-qty-wrap]").forEach(function (wrap) {
    var input = wrap.querySelector("[data-qty-input]");
    var dec = wrap.querySelector("[data-action='qty-decrease']");
    var inc = wrap.querySelector("[data-action='qty-increase']");
    if (dec) dec.addEventListener("click", function () {
      input.value = Math.max(1, parseInt(input.value || "1", 10) - 1);
    });
    if (inc) inc.addEventListener("click", function () {
      input.value = parseInt(input.value || "1", 10) + 1;
    });
  });

  // PDP image/video gallery — thumbnail click swaps the main display. Thumbs
  // are <button> elements wrapping an <img> so they are keyboard reachable,
  // so the source comes from data-image/data-video rather than the
  // element's own src. The video thumb swaps the main <img> for a <video>
  // (and back again) so the video plays inline among the product photos
  // instead of appearing as a separate block on the page.
  document.querySelectorAll("[data-gallery-thumb]").forEach(function (thumb) {
    thumb.addEventListener("click", function () {
      var main = document.querySelector("[data-gallery-main]");
      if (!main) return;
      var type = thumb.dataset.type || "image";

      document.querySelectorAll("[data-gallery-thumb]").forEach(function (t) {
        t.classList.remove("active");
        if (t.hasAttribute("aria-pressed")) t.setAttribute("aria-pressed", "false");
      });
      thumb.classList.add("active");
      if (thumb.hasAttribute("aria-pressed")) thumb.setAttribute("aria-pressed", "true");

      if (type === "video") {
        var videoSrc = thumb.dataset.video;
        if (!videoSrc) return;
        if (main.tagName !== "VIDEO") {
          var video = document.createElement("video");
          video.setAttribute("data-gallery-main", "");
          video.controls = true;
          video.preload = "metadata";
          video.setAttribute("aria-label", thumb.getAttribute("aria-label") || "Product video");
          main.replaceWith(video);
          main = video;
        }
        main.src = videoSrc;
        main.load();
        return;
      }

      var source = thumb.dataset.image || (thumb.querySelector("img") || {}).src || thumb.src;
      if (!source) return;
      if (main.tagName !== "IMG") {
        var img = document.createElement("img");
        img.setAttribute("data-gallery-main", "");
        img.setAttribute("fetchpriority", "high");
        img.decoding = "async";
        var thumbImg = thumb.querySelector("img");
        img.alt = thumbImg ? thumbImg.alt : "";
        main.replaceWith(img);
        main = img;
      }
      main.src = source;
    });
  });

  // PDP main-image hover zoom — moving the mouse over the image scales it
  // up and pans so the point under the cursor stays under the cursor,
  // giving a closer look without opening the lightbox below. Mouse-only
  // (see the `hover: none` CSS rule), so touch devices get the lightbox's
  // tap-to-open instead, where native pinch-zoom takes over.
  document.querySelectorAll("[data-gallery-zoom]").forEach(function (frame) {
    frame.addEventListener("mousemove", function (e) {
      var img = frame.querySelector("img[data-gallery-main]");
      if (!img) return;
      var rect = frame.getBoundingClientRect();
      var x = ((e.clientX - rect.left) / rect.width) * 100;
      var y = ((e.clientY - rect.top) / rect.height) * 100;
      img.style.transformOrigin = x + "% " + y + "%";
      frame.classList.add("is-zoomed");
    });
    frame.addEventListener("mouseleave", function () {
      frame.classList.remove("is-zoomed");
      var img = frame.querySelector("img[data-gallery-main]");
      if (img) img.style.transformOrigin = "center center";
    });
  });

  // PDP full-screen image viewer — opened by clicking/tapping the main
  // photo (desktop hover-zoom above has no touch equivalent). Space/Enter
  // also opens it, matching the frame's own role="button"/tabindex="0".
  (function () {
    var frame = document.querySelector("[data-gallery-zoom]");
    var lightbox = document.querySelector("[data-pdp-lightbox]");
    var lightboxImg = lightbox ? lightbox.querySelector("[data-pdp-lightbox-img]") : null;
    var closeBtn = document.querySelector("[data-pdp-lightbox-close]");
    if (!frame || !lightbox || !lightboxImg) return;

    function open() {
      var img = frame.querySelector("img[data-gallery-main]");
      if (!img) return; // the video thumb swaps data-gallery-main to a <video>; nothing to zoom there
      lightboxImg.src = img.src;
      lightboxImg.alt = img.alt;
      lightbox.classList.add("is-open");
      lightbox.setAttribute("aria-hidden", "false");
    }
    function close() {
      lightbox.classList.remove("is-open");
      lightbox.setAttribute("aria-hidden", "true");
    }

    frame.addEventListener("click", open);
    frame.addEventListener("keydown", function (e) {
      if (e.key === "Enter" || e.key === " ") {
        e.preventDefault();
        open();
      }
    });
    if (closeBtn) closeBtn.addEventListener("click", close);
    lightbox.addEventListener("click", function (e) {
      if (e.target === lightbox) close(); // backdrop, not the image itself
    });
    document.addEventListener("keydown", function (e) {
      if (e.key === "Escape") close();
    });
  })();

  // Condenses the sticky site header on scroll — see the is-condensed CSS
  // rule — so the mobile category-chip row isn't permanently pinned to
  // the top of the screen for the rest of the page. Toggled via rAF so the
  // scroll handler itself stays cheap.
  (function () {
    var header = document.querySelector(".site-header");
    if (!header) return;
    var ticking = false;
    function sync() {
      header.classList.toggle("is-condensed", window.scrollY > 32);
      ticking = false;
    }
    window.addEventListener("scroll", function () {
      if (ticking) return;
      ticking = true;
      window.requestAnimationFrame(sync);
    }, { passive: true });
    sync();
  })();

  // PDP sticky "Add to Cart" bar — appears once the page's own quantity /
  // Add to Cart / Buy Now row scrolls out of view, so shoppers reading the
  // description or reviews further down don't have to scroll back up to buy.
  var pdpActions = document.querySelector("[data-pdp-actions]");
  var pdpStickyBar = document.querySelector("[data-pdp-sticky-bar]");
  if (pdpActions && pdpStickyBar && "IntersectionObserver" in window) {
    new IntersectionObserver(function (entries) {
      var visible = entries[0].isIntersecting;
      pdpStickyBar.classList.toggle("is-visible", !visible);
      pdpStickyBar.setAttribute("aria-hidden", visible ? "true" : "false");
    }).observe(pdpActions);
  }

  // Product card color swatches — previews that variant's own photo on the
  // card itself, so shoppers can browse colors without leaving the grid.
  // Scoped to the swatch's own card so this works with many cards on one page.
  document.querySelectorAll(".js-card-swatch").forEach(function (swatch) {
    swatch.addEventListener("click", function () {
      var card = swatch.closest(".product-card");
      if (!card) return;
      var mainImage = card.querySelector('[data-role="primary"]');
      var source = swatch.dataset.image;
      if (mainImage && source) mainImage.src = source;
      card.querySelectorAll(".js-card-swatch").forEach(function (s) {
        s.setAttribute("aria-pressed", "false");
      });
      swatch.setAttribute("aria-pressed", "true");
    });
  });

  // Remove cart item row (visual only — no total recalculation in this prototype)
  document.querySelectorAll("[data-action='remove-cart-item']").forEach(function (btn) {
    btn.addEventListener("click", function (e) {
      e.preventDefault();
      var row = btn.closest("[data-cart-item]");
      if (row) {
        row.style.transition = "opacity 0.2s ease";
        row.style.opacity = "0";
        setTimeout(function () { row.remove(); }, 200);
      }
    });
  });

  // Research page — "Add to Selection" toggle (visual only, no real staging list in this prototype)
  document.querySelectorAll("[data-action='toggle-select-product']").forEach(function (btn) {
    btn.addEventListener("click", function () {
      var selected = btn.classList.toggle("btn-accent");
      btn.classList.toggle("btn-outline-secondary");
      btn.innerHTML = selected
        ? '<i class="bi bi-check-lg"></i> Added to Selection'
        : '<i class="bi bi-plus-lg"></i> Add to Selection';
    });
  });

  // Category → Subcategory dependent dropdown (admin product customize page)
  var SUBCATEGORY_MAP = {
    "Electronics": ["Headphones & Audio", "Smart Watches", "Phone Accessories", "Computer Accessories", "Cameras"],
    "Home & Living": ["Kitchen & Dining", "Furniture", "Bedding", "Decor", "Storage & Organization"],
    "Fashion": ["Men's Clothing", "Women's Clothing", "Shoes", "Bags & Accessories", "Jewelry"],
    "Beauty & Health": ["Skincare", "Haircare", "Personal Care", "Wellness"],
    "Sports & Outdoors": ["Fitness Equipment", "Outdoor Gear", "Activewear", "Cycling"],
    "Toys & Games": ["Action Figures", "Board Games", "Educational Toys", "Outdoor Play"],
    "Automotive": ["Car Accessories", "Car Electronics", "Car Care"]
  };
  document.querySelectorAll("[data-category-select]").forEach(function (catSelect) {
    var subSelect = document.querySelector(catSelect.getAttribute("data-category-select"));
    if (!subSelect) return;
    var preselect = subSelect.getAttribute("data-preselect");
    function populate() {
      var subs = SUBCATEGORY_MAP[catSelect.value] || [];
      subSelect.innerHTML = subs.map(function (s) {
        var selected = (s === preselect) ? " selected" : "";
        return '<option' + selected + '>' + s + '</option>';
      }).join("");
    }
    catSelect.addEventListener("change", populate);
    populate();
  });

  // Minimal rich-text editor (bold/italic/underline/lists/headings), backed
  // by a hidden textarea so the surrounding form keeps posting plain HTML
  // under the same field name — no change needed on the server side.
  document.querySelectorAll("[data-rich-text-editor]").forEach(function (wrap) {
    var surface = wrap.querySelector("[data-rte-surface]");
    var source = wrap.querySelector("[data-rte-source]");
    if (!surface || !source) return;

    surface.innerHTML = source.value;

    function sync() {
      source.value = surface.innerHTML;
      source.dispatchEvent(new Event("input", { bubbles: true }));
    }

    surface.addEventListener("input", sync);
    surface.addEventListener("blur", sync);

    wrap.querySelectorAll("[data-rte-command]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        surface.focus();
        document.execCommand(btn.getAttribute("data-rte-command"), false, btn.getAttribute("data-rte-value") || undefined);
        sync();
      });
    });

    // Bullet/numbered list line spacing: applies to the list the cursor is
    // in (or every list in the editor, if nothing is selected inside one),
    // storing the choice as inline styles so it's kept with the saved HTML.
    var spacingSelect = wrap.querySelector("[data-rte-line-spacing]");
    if (spacingSelect) {
      spacingSelect.addEventListener("change", function () {
        var value = spacingSelect.value;
        if (!value) return;
        var parts = value.split("|");
        var lineHeight = parts[0];
        var gap = parts[1] + "px";

        var lists = [];
        var selection = window.getSelection();
        var node = selection && selection.rangeCount ? selection.getRangeAt(0).commonAncestorContainer : null;
        while (node && node !== surface) {
          if (node.nodeType === 1 && (node.tagName === "UL" || node.tagName === "OL")) {
            lists.push(node);
            break;
          }
          node = node.parentNode;
        }
        if (!lists.length) {
          lists = Array.prototype.slice.call(surface.querySelectorAll("ul, ol"));
        }

        lists.forEach(function (list) {
          list.style.lineHeight = lineHeight;
          Array.prototype.forEach.call(list.children, function (li) {
            if (li.tagName === "LI") {
              li.style.marginBottom = gap;
            }
          });
        });

        sync();
        spacingSelect.selectedIndex = 0;
      });
    }
  });

  // Simple countdown for deal timers ([data-countdown="HH:MM:SS"])
  document.querySelectorAll("[data-countdown]").forEach(function (el) {
    var parts = el.getAttribute("data-countdown").split(":").map(Number);
    var remaining = parts[0] * 3600 + parts[1] * 60 + parts[2];
    setInterval(function () {
      if (remaining <= 0) return;
      remaining -= 1;
      var h = String(Math.floor(remaining / 3600)).padStart(2, "0");
      var m = String(Math.floor((remaining % 3600) / 60)).padStart(2, "0");
      var s = String(remaining % 60).padStart(2, "0");
      el.textContent = h + ":" + m + ":" + s;
    }, 1000);
  });
});
