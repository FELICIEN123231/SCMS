(function () {
  'use strict';

  var dialog = document.getElementById('template-preview-dialog');
  var title = document.getElementById('template-preview-title');
  var description = document.getElementById('template-preview-description');
  var stage = document.getElementById('template-preview-stage');

  if (!dialog || !title || !description || !stage) {
    return;
  }

  document.addEventListener('click', function (event) {
    var previewButton = event.target.closest('[data-preview-template]');
    if (previewButton) {
      var tile = previewButton.closest('.template-tile');
      var preview = tile ? tile.querySelector('.tile-preview') : null;
      if (!tile || !preview) {
        return;
      }

      title.textContent = tile.getAttribute('data-template-name') || 'Card template';
      description.textContent = [
        tile.getAttribute('data-template-type'),
        tile.getAttribute('data-template-status'),
        tile.getAttribute('data-template-default') === 'true' ? 'Current default' : ''
      ].filter(Boolean).join(' · ');

      stage.replaceChildren();
      Array.prototype.forEach.call(preview.childNodes, function (node) {
        stage.appendChild(node.cloneNode(true));
      });
      stage.classList.toggle('is-portrait', preview.classList.contains('is-portrait'));

      if (!dialog.open) {
        dialog.showModal();
      }
      return;
    }

    if (event.target.closest('[data-close-template-preview]')) {
      dialog.close();
    }
  });

  dialog.addEventListener('click', function (event) {
    if (event.target === dialog) {
      dialog.close();
    }
  });
})();
