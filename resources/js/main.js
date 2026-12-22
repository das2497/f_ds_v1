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

  // Desktop category mega-nav — dropdown panels are position: fixed (see
  // theme.css), so they are placed here to keep them inside the viewport.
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

  // "All stores" dropdown in the desktop nav — hover opens it for a mouse,
  // click/Enter toggles it for keyboard and touch.
  var storesMenu = document.querySelector("[data-stores-menu]");
  if (storesMenu) {
    var storesButton = storesMenu.querySelector("button");

    var setStoresOpen = function (open) {
      storesMenu.classList.toggle("is-open", open);
      storesButton.setAttribute("aria-expanded", open ? "true" : "false");
    };

    storesMenu.addEventListener("pointerenter", function (e) {
      if (e.pointerType === "mouse") setStoresOpen(true);
    });
    storesMenu.addEventListener("pointerleave", function (e) {
      if (e.pointerType === "mouse") setStoresOpen(false);
    });
    storesButton.addEventListener("click", function (e) {
      // A mouse has already opened it by hovering; keyboard and touch toggle.
      var isMouse = e.pointerType === "mouse" && e.detail > 0;
      setStoresOpen(isMouse || !storesMenu.classList.contains("is-open"));
    });
    document.addEventListener("click", function (e) {
      if (!storesMenu.contains(e.target)) setStoresOpen(false);
    });
    storesMenu.addEventListener("focusout", function (e) {
      if (e.relatedTarget && !storesMenu.contains(e.relatedTarget)) setStoresOpen(false);
    });
    storesMenu.addEventListener("keydown", function (e) {
      if (e.key === "Escape") {
        setStoresOpen(false);
        storesButton.focus();
      }
    });
  }

  // Header search suggestions — matching categories and products while the
  // shopper types. Enter without a highlighted suggestion still submits the normal search.
  var searchForm = document.querySelector("[data-search-suggest]");
  if (searchForm) {
    var searchInput = searchForm.querySelector("input[name='q']");
    var searchPanel = searchForm.querySelector("[data-search-panel]");
    var searchList = searchPanel.querySelector("[role='listbox']");
    var searchNote = searchPanel.querySelector("[data-search-note]");
    var searchAll = searchPanel.querySelector("[data-search-all]");
    var searchCache = new Map();
    var searchTimer = null;
    var searchRequest = null;
    var activeOption = -1;

    var searchOptions = function () {
      return Array.from(searchList.querySelectorAll("[role='option']"));
    };

    var setActiveOption = function (index) {
      var options = searchOptions();
      activeOption = index;
      options.forEach(function (option, i) {
        option.setAttribute("aria-selected", i === index ? "true" : "false");
      });
      if (index >= 0) {
        searchInput.setAttribute("aria-activedescendant", options[index].id);
        options[index].scrollIntoView({ block: "nearest" });
      } else {
        searchInput.removeAttribute("aria-activedescendant");
      }
    };

    var closeSearch = function () {
      clearTimeout(searchTimer);
      if (searchRequest) searchRequest.abort();
      searchPanel.classList.add("d-none");
      searchInput.setAttribute("aria-expanded", "false");
      setActiveOption(-1);
    };

    var showSuggestions = function (term, data) {
      var products = data.products;
      var shownTerm = data.corrected_term || term;
      var options = 0;
      var buildOption = function (url, className, children) {
        var option = document.createElement("a");
        option.className = "search-suggest__item " + className;
        option.id = "siteSearchOption" + options++;
        option.href = url;
        option.tabIndex = -1;
        option.setAttribute("role", "option");
        option.append.apply(option, children);
        return option;
      };
      var buildText = function (className, text) {
        var span = document.createElement("span");
        span.className = className;
        span.textContent = text;
        return span;
      };
      var buildGroup = function (label, items) {
        var group = document.createElement("div");
        group.className = "search-suggest__group";
        group.setAttribute("role", "group");
        group.setAttribute("aria-label", label);
        var heading = buildText("search-suggest__heading", label);
        heading.setAttribute("aria-hidden", "true");
        group.append.apply(group, [heading].concat(items));
        return group;
      };

      var groups = [];
      if (data.categories.length) {
        groups.push(buildGroup("Categories", data.categories.map(function (category) {
          var icon = document.createElement("i");
          icon.className = "bi " + category.icon;
          icon.setAttribute("aria-hidden", "true");
          var children = [icon, buildText("search-suggest__title", category.name)];
          if (category.parent) children.push(buildText("search-suggest__parent", "in " + category.parent));
          return buildOption(category.url, "search-suggest__item--category", children);
        })));
      }
      if (products.length) {
        groups.push(buildGroup("Products", products.map(function (product) {
          var thumb = document.createElement("span");
          thumb.className = "search-suggest__thumb";
          if (product.image) {
            var img = document.createElement("img");
            img.src = product.image;
            img.alt = "";
            img.addEventListener("error", function () { img.remove(); });
            thumb.appendChild(img);
          }
          return buildOption(product.url, "", [
            thumb,
            buildText("search-suggest__title", product.title),
            buildText("search-suggest__price", product.price),
          ]);
        })));
      }
      searchList.replaceChildren.apply(searchList, groups);
      var isEmpty = products.length === 0;
      var note = "";
      if (isEmpty) note = "No products match “" + term + "”";
      else if (data.corrected_term) note = "Showing results for “" + shownTerm + "”";
      searchNote.textContent = note;
      searchNote.classList.toggle("d-none", !note);
      searchAll.textContent = "See all results for “" + shownTerm + "”";
      searchAll.classList.toggle("d-none", isEmpty);
      searchPanel.classList.remove("d-none");
      searchInput.setAttribute("aria-expanded", "true");
      setActiveOption(-1);
    };

    var loadSuggestions = function () {
      var term = searchInput.value.trim();
      clearTimeout(searchTimer);
      if (searchRequest) searchRequest.abort();
      if (term.length < 2) return closeSearch();
      if (searchCache.has(term)) return showSuggestions(term, searchCache.get(term));

      searchTimer = setTimeout(function () {
        var request = new AbortController();
        searchRequest = request;
        fetch(searchForm.dataset.searchSuggest + "?q=" + encodeURIComponent(term), {
          headers: { Accept: "application/json" },
          signal: request.signal,
        }).then(function (response) {
          if (!response.ok) throw new Error("Search suggestions failed: " + response.status);
          return response.json();
        }).then(function (data) {
          searchCache.set(term, data);
          if (!request.signal.aborted) showSuggestions(term, data);
        }).catch(function () {
          // Suggestions are optional; the search itself still works.
          if (!request.signal.aborted) closeSearch();
        });
      }, 200);
    };

    searchInput.addEventListener("input", loadSuggestions);
    searchInput.addEventListener("focus", loadSuggestions);
    searchInput.addEventListener("keydown", function (e) {
      if (searchPanel.classList.contains("d-none")) return;
      var count = searchOptions().length;
      if (e.key === "Escape") {
        e.preventDefault();
        closeSearch();
      } else if (e.key === "ArrowDown" && count) {
        e.preventDefault();
        setActiveOption(activeOption + 1 < count ? activeOption + 1 : -1);
      } else if (e.key === "ArrowUp" && count) {
        e.preventDefault();
        setActiveOption(activeOption < 0 ? count - 1 : activeOption - 1);
      } else if (e.key === "Enter" && activeOption >= 0) {
        e.preventDefault();
        window.location.href = searchOptions()[activeOption].href;
      }
    });
    document.addEventListener("click", function (e) {
      if (!searchForm.contains(e.target)) closeSearch();
    });
    searchForm.addEventListener("focusout", function (e) {
      if (e.relatedTarget && !searchForm.contains(e.relatedTarget)) closeSearch();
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
      var badge = document.querySelector("[data-cart-badge]");
      if (badge) {
        var count = parseInt(badge.textContent || "0", 10) + 1;
        badge.textContent = count;
        badge.classList.remove("d-none");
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

  // Slides the PDP main photo out and the next one in. A copy of the old
  // photo stays in view until the new one has loaded, so a slow connection
  // never shows an empty frame. direction: 1 = next, -1 = previous. Visitors
  // whose device asks for reduced motion get a fade instead.
  var gallerySlide = 0;
  window.slideGalleryImage = function (main, source, direction) {
    if (main.getAttribute("src") === source) return;
    var frame = main.closest(".pdp-gallery-stage .pdp-gallery-main");
    var reducedMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    if (!frame || !main.animate) {
      main.src = source;
      return;
    }

    var slide = ++gallerySlide;
    var old = frame.querySelector(".pdp-gallery-old");
    // Clicked again before the last photo had loaded: keep showing the copy.
    if (!old || !main.classList.contains("is-loading")) {
      if (old) old.remove();
      old = main.cloneNode();
      old.removeAttribute("data-gallery-main");
      old.removeAttribute("style");
      old.alt = "";
      old.setAttribute("aria-hidden", "true");
      old.classList.add("pdp-gallery-old");
      main.after(old);
    }
    main.getAnimations().forEach(function (animation) {
      if (!(window.CSSTransition && animation instanceof CSSTransition)) animation.cancel();
    });
    main.classList.add("is-loading");
    main.src = source;

    var start = function () {
      if (slide !== gallerySlide) return;
      main.classList.remove("is-loading");
      var timing = { duration: 400, easing: "cubic-bezier(0.4, 0, 0.2, 1)", fill: "backwards" };
      if (!reducedMotion) {
        main.animate([{ transform: "translateX(" + direction * 100 + "%)" }, { transform: "none" }], timing);
      }
      old.animate(reducedMotion
        ? [{ opacity: 1 }, { opacity: 0 }]
        : [{ transform: "none" }, { transform: "translateX(" + direction * -100 + "%)" }], timing)
        .onfinish = function () { old.remove(); };
    };
    main.decode().then(start, start);
  };
  // Set by the arrows, so wrapping from the last photo to the first still
  // moves forwards.
  var galleryDirection = 0;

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
      var thumbs = Array.prototype.slice.call(document.querySelectorAll("[data-gallery-thumb]"));
      var previous = thumbs.findIndex(function (t) { return t.classList.contains("active"); });
      var direction = galleryDirection || (thumbs.indexOf(thumb) < previous ? -1 : 1);

      document.querySelectorAll("[data-gallery-thumb]").forEach(function (t) {
        t.classList.remove("active");
        if (t.hasAttribute("aria-pressed")) t.setAttribute("aria-pressed", "false");
      });
      thumb.classList.add("active");
      if (thumb.hasAttribute("aria-pressed")) thumb.setAttribute("aria-pressed", "true");

      // Scrolls only the strip itself — scrollIntoView could move the page.
      var strip = thumb.closest(".pdp-gallery-thumbs");
      if (strip) {
        strip.scrollTo({ left: thumb.offsetLeft - (strip.clientWidth - thumb.offsetWidth) / 2, behavior: "smooth" });
      }

      if (type === "video") {
        var videoSrc = thumb.dataset.video;
        if (!videoSrc) return;
        if (main.tagName !== "VIDEO") {
          gallerySlide++;
          var old = main.parentElement.querySelector(".pdp-gallery-old");
          if (old) old.remove();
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
        img.src = source;
        return;
      }
      window.slideGalleryImage(main, source, direction);
    });
  });

  // PDP gallery previous/next arrows — step through the thumbs, wrapping
  // around at either end. With no active thumb (a variant photo that isn't
  // in the gallery) they start from the first/last one.
  document.querySelectorAll("[data-gallery-step]").forEach(function (arrow) {
    arrow.addEventListener("click", function () {
      var thumbs = Array.prototype.slice.call(document.querySelectorAll("[data-gallery-thumb]"));
      if (!thumbs.length) return;
      var step = parseInt(arrow.dataset.galleryStep, 10);
      var current = thumbs.findIndex(function (t) { return t.classList.contains("active"); });
      var next = current === -1 ? (step > 0 ? 0 : thumbs.length - 1) : (current + step + thumbs.length) % thumbs.length;
      galleryDirection = step;
      thumbs[next].click();
      galleryDirection = 0;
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

  // Description effects that play once as they scroll into view. Without
  // this script the elements are simply visible from the start.
  if ("IntersectionObserver" in window) {
    var revealObserver = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        entry.target.classList.add("is-visible");
        revealObserver.unobserve(entry.target);
      });
    }, { rootMargin: "0px 0px -8% 0px" });
    document.querySelectorAll(".vendor-description").forEach(function (description) {
      description.classList.add("is-animated");
      description.querySelectorAll(".rte-fade-up, .rte-zoom-in").forEach(function (el) {
        revealObserver.observe(el);
      });
    });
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
