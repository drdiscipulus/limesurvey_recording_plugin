// SPDX-License-Identifier: GPL-3.0-only

/*
 * Behaviour of the Recordings page (services/RecordingsPage.php renders the
 * markup; this script only enhances it, the page also works without it).
 *
 * - Header: LimeSurvey's survey top bar comes from its core layout, so the
 *   page adjusts it in the browser to match the Responses page: the
 *   breadcrumb gets "Responses and statistics / Recordings" and the survey
 *   buttons give way to "Back to responses".
 * - Selection: select-all, the count of selected rows and the bulk actions.
 * - Action menus: opened above the scrolling table, as LimeSurvey's grids do.
 * - Confirmation before deleting; a single delete does not take checked rows.
 * - Filters submit on Enter and on change, like LimeSurvey's grid filters.
 *
 * Texts and URLs come from the JSON in the root element's data-mrq-page.
 */
(function () {
  "use strict";

  function forEach(list, callback) {
    Array.prototype.forEach.call(list, callback);
  }

  function adjustHeader(page) {
    var crumbs = document.querySelector(".title-bar-breadcrumb");
    if (crumbs && !crumbs.querySelector("[data-mrq-crumb]")) {
      forEach(crumbs.querySelectorAll(".breadcrumb-item.active"), function (item) {
        item.classList.remove("active");
        item.removeAttribute("aria-current");
      });
      var link = document.createElement("li");
      link.className = "breadcrumb-item";
      link.setAttribute("data-mrq-crumb", "");
      var anchor = document.createElement("a");
      anchor.href = page.responsesUrl;
      anchor.textContent = page.responsesLabel;
      link.appendChild(anchor);
      crumbs.appendChild(link);

      var here = document.createElement("li");
      here.className = "breadcrumb-item active";
      here.setAttribute("aria-current", "page");
      here.setAttribute("data-mrq-crumb", "");
      here.textContent = page.currentLabel;
      crumbs.appendChild(here);
    }

    var bars = document.querySelectorAll(".topbar .ls-topbar-buttons");
    if (bars.length && !document.querySelector("[data-mrq-back]")) {
      forEach(bars, function (bar) {
        forEach(bar.children, function (child) {
          child.classList.add("d-none");
        });
      });
      var back = document.createElement("a");
      back.className = "btn btn-outline-secondary";
      back.href = page.responsesUrl;
      back.setAttribute("data-mrq-back", "");
      var icon = document.createElement("i");
      icon.className = "ri-arrow-left-line me-1";
      icon.setAttribute("aria-hidden", "true");
      back.appendChild(icon);
      back.appendChild(document.createTextNode(page.backLabel));
      bars[0].appendChild(back);
    }
  }

  function setUpSelection(grid, page) {
    var all = grid.querySelector("[data-mrq-select-all]");
    var bar = grid.querySelector("[data-mrq-bulk]");
    var count = grid.querySelector("[data-mrq-selected-count]");
    var boxes = function () {
      return grid.querySelectorAll("[data-mrq-select]");
    };

    function update() {
      var selected = 0;
      forEach(boxes(), function (box) {
        if (box.checked) {
          selected += 1;
        }
      });
      bar.classList.toggle("d-none", selected === 0);
      count.textContent = page.selectedLabel.replace("%s", selected);
      if (all) {
        all.checked = selected > 0 && selected === boxes().length;
        all.indeterminate = selected > 0 && selected < boxes().length;
      }
    }

    if (all) {
      all.addEventListener("change", function () {
        forEach(boxes(), function (box) {
          box.checked = all.checked;
        });
        update();
      });
    }
    forEach(boxes(), function (box) {
      box.addEventListener("change", update);
    });

    // Confirm deletions. A single delete submits the same form as the bulk
    // actions, so the checked rows are cleared first and only that row goes.
    document.addEventListener("click", function (event) {
      var button = event.target.closest("[data-confirm]");
      if (!button) {
        return;
      }
      if (!window.confirm(button.getAttribute("data-confirm"))) {
        event.preventDefault();
        return;
      }
      if (button.hasAttribute("data-mrq-delete")) {
        forEach(boxes(), function (box) {
          box.checked = false;
        });
      }
    });

    update();
  }

  // The table scrolls horizontally, which would clip a dropdown inside it.
  // Like LimeSurvey's grids, the open menu is moved to the body and placed
  // with fixed positioning. Its buttons stay bound to their form (form="").
  function setUpActionMenus(grid) {
    if (!window.bootstrap || !window.bootstrap.Dropdown) {
      return;
    }
    forEach(grid.querySelectorAll("[data-mrq-actions] [data-bs-toggle=dropdown]"), function (toggle) {
      var menu = toggle.nextElementSibling;
      window.bootstrap.Dropdown.getOrCreateInstance(toggle, { popperConfig: { strategy: "fixed" } });
      if (menu) {
        toggle.addEventListener("show.bs.dropdown", function () {
          document.body.appendChild(menu);
        });
      }
    });
  }

  function setUpFilters() {
    var filter = document.getElementById("mrq-filter-form");
    if (!filter) {
      return;
    }
    forEach(document.querySelectorAll("[data-mrq-filter-response]"), function (field) {
      field.addEventListener("keydown", function (event) {
        if (event.key === "Enter") {
          event.preventDefault();
          filter.submit();
        }
      });
    });
    forEach(document.querySelectorAll("[data-mrq-question-filter], [data-mrq-page-size]"), function (field) {
      field.addEventListener("change", function () {
        filter.submit();
      });
    });
  }

  function run() {
    var root = document.querySelector("[data-mrq-recordings]");
    if (!root) {
      return;
    }
    var page = JSON.parse(root.getAttribute("data-mrq-page") || "{}");
    adjustHeader(page);
    var grid = root.querySelector("[data-mrq-grid]");
    if (grid) {
      setUpSelection(grid, page);
      setUpActionMenus(grid);
      setUpFilters();
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", run);
  } else {
    run();
  }
})();
