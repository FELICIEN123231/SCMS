(() => {
  const form = document.getElementById('template-generator-form');
  if (!form) return;

  const button = document.getElementById('template-generate-button');
  const status = document.getElementById('template-generator-status');
  const previewRegion = document.getElementById('template-preview-region');
  const preview = document.getElementById('template-preview');
  const prompt = document.getElementById('template-prompt');
  const cardType = document.getElementById('template-card-type');
  const primary = document.getElementById('template-primary-color');
  const saveDesign = document.getElementById('template-save-design');
  const saveType = document.getElementById('template-save-card-type');
  const saveButton = document.getElementById('template-save-button');
  const formFields = [...form.querySelectorAll('input, select, textarea')];
  let hasPreview = false;

  const invalidatePreview = () => {
    if (!hasPreview) return;
    hasPreview = false;
    if (saveDesign) saveDesign.value = '';
    if (saveButton) saveButton.disabled = true;
    previewRegion.hidden = true;
    status.textContent = 'Design settings changed. Generate a new preview before saving.';
  };
  form.addEventListener('input', invalidatePreview);
  form.addEventListener('change', invalidatePreview);

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!form.reportValidity()) return;

    formFields.forEach((field) => { field.disabled = true; });
    button.disabled = true;
    status.textContent = 'Generating preview...';
    hasPreview = false;
    previewRegion.hidden = true;
    if (saveDesign) saveDesign.value = '';
    if (saveButton) saveButton.disabled = true;

    try {
      const response = await fetch('ai_generate_template.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': form.dataset.csrfToken
        },
        body: JSON.stringify({
          prompt: prompt.value.trim(),
          type: cardType.value,
          primary: primary.value,
          school_id: Number(form.dataset.schoolId)
        })
      });
      const result = await response.json();

      if (!response.ok) {
        throw new Error(result.error || 'Could not generate the design.');
      }
      if (!result.design || typeof result.preview_html !== 'string') {
        throw new Error('The server returned an invalid preview.');
      }

      preview.innerHTML = result.preview_html;
      previewRegion.hidden = false;
      hasPreview = true;
      if (saveDesign && saveType && saveButton) {
        saveDesign.value = JSON.stringify(result.design);
        saveType.value = cardType.value;
        saveButton.disabled = false;
      }
      status.textContent = result.generation_mode === 'local'
        ? 'Local prompt-based preview generated (no external AI API used). Review it before saving.'
        : 'AI preview generated. Review it before saving.';
    } catch (error) {
      status.textContent = error instanceof SyntaxError
        ? 'The server returned an unexpected response. Refresh the page and try again.'
        : error instanceof Error ? error.message : 'Could not generate the design. Please try again.';
    } finally {
      formFields.forEach((field) => { field.disabled = false; });
      button.disabled = false;
    }
  });
})();
