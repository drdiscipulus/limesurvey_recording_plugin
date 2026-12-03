// SPDX-License-Identifier: GPL-3.0-only

/*
 * Entry point: creates one controller per rendered recorder shell and guards
 * LimeSurvey's survey form against submitting unfinished recordings.
 *
 * The plugin passes one config per recording question to bootstrapQuestion()
 * or, before this script has run, queues it in
 * window.MediaRecordingQuestionBootstrap. Configs are survey-wide, so they
 * may include questions rendered on other pages; those are ignored.
 */
(function () {
  "use strict";

  var shared = window.MediaRecordingQuestion || {};
  var Config = shared.Config;
  var Dom = shared.Dom;
  var Controller = shared.Controller;

  if (!Config || !Dom || !Controller) {
    throw new Error("MediaRecordingQuestion modules must load before the bootstrap.");
  }

  var registry = shared.controllers = shared.controllers || {};
  var guardedForms = new WeakSet();

  function findBlockingController(form) {
    var shells = form.querySelectorAll(Dom.SELECTORS.root);
    for (var i = 0; i < shells.length; i += 1) {
      var controller = shells[i].__mediaRecordingQuestionController;
      // Hidden (irrelevant) questions never block navigation.
      if (controller && !controller.destroyed && shells[i].getClientRects().length && controller.blocksFormSubmission()) {
        return controller;
      }
    }
    return null;
  }

  function handleFormSubmit(event) {
    // LimeSurvey permits returning to an earlier page before answering this one.
    if (event.submitter && event.submitter.name === "move" && event.submitter.value === "moveprev") {
      return;
    }
    var blocking = findBlockingController(event.currentTarget);
    if (blocking) {
      event.preventDefault();
      blocking.showSubmitBlockedNotice();
    }
  }

  // LimeSurvey owns the form and validates mandatory answers; this guard only
  // protects unfinished recordings and running operations.
  function guardForm(anchor) {
    var form = anchor.closest("form");
    if (form && !guardedForms.has(form)) {
      form.addEventListener("submit", handleFormSubmit);
      guardedForms.add(form);
    }
  }

  function register(shell, controller) {
    shell.__mediaRecordingQuestionController = controller;
    registry[String(controller.config.questionId || Math.random())] = controller;
    guardForm(controller.questionRoot);
  }

  /** Create (or refresh) the controller for one queued question config. */
  function bootstrapQuestion(config) {
    // A host may replace question DOM between bootstrap calls without unloading.
    Object.keys(registry).forEach(function (key) {
      if (!registry[key].root.isConnected) { registry[key].destroy(); }
    });

    var binding = Dom.resolveBindingContext(config || {});
    var shell = binding.shellRoot;
    if (!shell) {
      return null;
    }
    if (shell.__mediaRecordingQuestionController) {
      shell.__mediaRecordingQuestionController.refreshConfig(config || {});
      return shell.__mediaRecordingQuestionController;
    }

    var controller = new Controller(shell, Config.merge(Dom.extractConfig(shell), config || {}), binding);
    register(shell, controller);
    return controller;
  }

  function flushBootstrapQueue() {
    (window.MediaRecordingQuestionBootstrap || []).forEach(bootstrapQuestion);
  }

  shared.bootstrapQuestion = bootstrapQuestion;
  window.MediaRecordingQuestion = shared;

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", flushBootstrapQueue);
  } else {
    flushBootstrapQueue();
  }
})();
