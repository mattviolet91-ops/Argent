// Comportements de l'interface. Aucun framework : chaque bloc est autonome.
(function () {
  'use strict';

  // Le mode sombre suit le téléphone : l'ancien choix manuel est effacé.
  try { localStorage.removeItem('theme'); } catch (e) { /* ignoré */ }

  // Barre du haut : le titre y apparaît quand le grand titre de la page est passé dessous.
  var bar = document.querySelector('[data-page-bar]');
  var title = document.querySelector('.main h1');
  if (bar) {
    var follow = function () {
      var limit = bar.getBoundingClientRect().bottom;
      bar.classList.toggle('is-scrolled', title ? title.getBoundingClientRect().bottom < limit : window.scrollY > 8);
    };
    window.addEventListener('scroll', follow, { passive: true });
    window.addEventListener('resize', follow);
    follow();
  }

  // La page ouverte est visible dans les pastilles de la section.
  var activeTab = document.querySelector('.section-tabs .is-active');
  if (activeTab) {
    var tabs = activeTab.parentNode;
    tabs.scrollLeft = activeTab.offsetLeft - tabs.offsetLeft - (tabs.clientWidth - activeTab.offsetWidth) / 2;
  }

  // Menu de la période : la page change dès le choix ; « Dates… » montre les deux dates.
  document.querySelectorAll('[data-period]').forEach(function (form) {
    var select = form.querySelector('[data-period-select]');
    var dates = form.querySelector('[data-period-dates]');
    select.addEventListener('change', function () {
      var custom = select.value === 'perso';
      if (dates) {
        dates.hidden = !custom;
        dates.querySelectorAll('input').forEach(function (input) { input.disabled = !custom; });
      }
      if (!custom) { form.submit(); }
    });
  });

  // Recherche : les pages de l'app se trient pendant qu'on tape, sans tenir compte des accents.
  document.querySelectorAll('[data-search]').forEach(function (sheet) {
    var plain = function (text) { return text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
    var input = sheet.querySelector('[data-search-input]');
    var items = sheet.querySelectorAll('[data-search-item]');
    var filter = function () {
      var wanted = plain(input.value.trim());
      items.forEach(function (item) { item.hidden = plain(item.getAttribute('data-search-item')).indexOf(wanted) === -1; });
    };
    input.addEventListener('input', filter);
    filter();
  });

  // Feuilles (menu « Plus », ajout rapide).
  document.querySelectorAll('[data-open-sheet]').forEach(function (button) {
    button.addEventListener('click', function () {
      var sheet = document.getElementById(button.getAttribute('data-open-sheet'));
      if (!sheet || !sheet.showModal) { return; }
      sheet.showModal();
      var search = sheet.querySelector('[data-search-input]');
      if (search) { search.focus(); }
    });
  });
  document.querySelectorAll('dialog.sheet').forEach(function (sheet) {
    sheet.addEventListener('click', function (event) {
      if (event.target === sheet) { sheet.close(); }
    });
    sheet.querySelectorAll('[data-close-sheet]').forEach(function (button) {
      button.addEventListener('click', function () { sheet.close(); });
    });
  });

  // Demande de confirmation avant une action sensible.
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (!window.confirm(form.getAttribute('data-confirm'))) { event.preventDefault(); }
    });
  });

  // Formulaires longs à traiter : bouton désactivé et message d'attente.
  document.querySelectorAll('form[data-busy]').forEach(function (form) {
    form.addEventListener('submit', function () {
      // form.elements : avec le bouton « Enregistrer » du haut de la feuille, rangé hors du formulaire.
      Array.prototype.filter.call(form.elements, function (field) { return field.type === 'submit'; }).forEach(function (button) {
        button.disabled = true;
        button.textContent = form.getAttribute('data-busy');
      });
    });
  });

  // Service worker : notifications seulement (aucune page gardée sur l'appareil).
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js').catch(function () { /* navigateur non compatible */ });
  }
})();
