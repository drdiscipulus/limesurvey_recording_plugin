// SPDX-License-Identifier: GPL-3.0-only

/*
 * Layout diagnostics for phones (docs/developer/testing.md, "Layout panel on
 * a real phone"). Off unless the survey URL carries ?mrqdebug=1: then a panel
 * at the bottom of the page shows the sizes of the recorder's video elements,
 * refreshed twice a second. It shows nothing about the respondent and sends
 * nothing anywhere. Independent of the other modules.
 */
(function () {
  "use strict";

  function startLayoutDebug() {
    // LimeSurvey's next pages are POSTs to the bare survey URL, so the flag is
    // remembered for this tab once seen; ?mrqdebug=0 switches it off again.
    var storage = null;
    try {
      storage = window.sessionStorage;
    } catch (error) {
      storage = null;
    }
    if (/[?&]mrqdebug=0(&|$)/.test(window.location.search) && storage) {
      storage.removeItem("mrqdebug");
    }
    var requested = /[?&#]mrqdebug=1(&|$)/.test(window.location.search + window.location.hash);
    if (requested && storage) {
      storage.setItem("mrqdebug", "1");
    }
    if (!(requested || (storage && storage.getItem("mrqdebug") === "1")) || document.querySelector("[data-mrq-debug]")) {
      return;
    }
    var panel = document.createElement("pre");
    panel.setAttribute("data-mrq-debug", "");
    panel.style.cssText = "position:fixed;left:0;right:0;bottom:0;z-index:99999;margin:0;padding:6px;" +
      "max-height:45vh;overflow:auto;font:11px/1.3 monospace;background:rgba(0,0,0,0.8);color:#fff;white-space:pre-wrap;pointer-events:none";
    document.body.appendChild(panel);

    var describe = function (name, video) {
      if (!video) {
        return name + ": -";
      }
      var style = window.getComputedStyle(video);
      var rect = video.getBoundingClientRect();
      var track = video.srcObject && video.srcObject.getVideoTracks ? video.srcObject.getVideoTracks()[0] : null;
      var settings = track && track.getSettings ? track.getSettings() : null;
      return name + (video.hidden ? " (hidden)" : "") +
        "\n  box " + Math.round(rect.width) + "x" + Math.round(rect.height) +
        " client " + video.clientWidth + "x" + video.clientHeight +
        "\n  video " + video.videoWidth + "x" + video.videoHeight +
        (settings ? " track " + settings.width + "x" + settings.height : "") +
        "\n  css w " + style.width + " h " + style.height + " fit " + style.objectFit +
        " ratio " + style.aspectRatio + " display " + style.display +
        "\n  attr " + (video.getAttribute("width") || "-") + "x" + (video.getAttribute("height") || "-");
    };

    window.setInterval(function () {
      var lines = ["mrqdebug  viewport " + window.innerWidth + "x" + window.innerHeight + " dpr " + window.devicePixelRatio];
      Array.prototype.forEach.call(document.querySelectorAll("[data-mrq-root]"), function (root) {
        var preview = root.querySelector("[data-mrq-preview]");
        var rect = preview ? preview.getBoundingClientRect() : null;
        lines.push("state " + root.getAttribute("data-mrq-state") +
          (rect ? "  preview " + Math.round(rect.width) + "x" + Math.round(rect.height) : "") +
          (preview ? "  ratio " + (preview.style.getPropertyValue("--mrq-video-ratio") || "default") : ""));
        lines.push(describe("live", root.querySelector("[data-mrq-video-live]")));
        lines.push(describe("recorded", root.querySelector("[data-mrq-video-recorded]")));
      });
      panel.textContent = lines.join("\n");
    }, 500);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", startLayoutDebug);
  } else {
    startLayoutDebug();
  }
})();
