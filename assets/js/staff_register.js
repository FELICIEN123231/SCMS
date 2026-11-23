/**
 * SCMS Staff Self-Registration Wizard JavaScript Controller
 * Refined and production-ready with enhanced UI state handling
 */
document.addEventListener('DOMContentLoaded', () => {
  let currentStep = 1;
  const totalSteps = 5;

  const form = document.getElementById('staff-register-form');
  const btnNext = document.getElementById('btn-next');
  const btnPrev = document.getElementById('btn-prev');
  const btnSubmit = document.getElementById('btn-submit');

  const steps = document.querySelectorAll('.wizard-step');
  const stepperSteps = document.querySelectorAll('.stepper-step');
  const progressBar = document.getElementById('stepper-progress-bar');

  function updateWizardUI() {
    // Show active step panel
    steps.forEach((stepEl) => {
      const stepNum = parseInt(stepEl.getAttribute('data-step'), 10);
      stepEl.classList.toggle('active', stepNum === currentStep);
    });

    // Update stepper indicator icons
    stepperSteps.forEach((indicator) => {
      const stepNum = parseInt(indicator.getAttribute('data-step'), 10);
      indicator.classList.remove('active', 'completed');
      if (stepNum === currentStep) {
        indicator.classList.add('active');
      } else if (stepNum < currentStep) {
        indicator.classList.add('completed');
      }
    });

    // Update progress connecting line
    if (progressBar) {
      const progressPercent = ((currentStep - 1) / (totalSteps - 1)) * 100;
      progressBar.style.width = `${progressPercent}%`;
    }

    // Control navigation buttons visibility
    if (btnPrev) {
      btnPrev.style.display = currentStep === 1 ? 'none' : 'inline-flex';
    }
    if (btnNext) {
      btnNext.style.display = currentStep === totalSteps ? 'none' : 'inline-flex';
    }
    if (btnSubmit) {
      btnSubmit.style.display = currentStep === totalSteps ? 'inline-flex' : 'none';
    }

    if (currentStep === totalSteps) {
      populateReviewSummary();
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  function markInvalid(element, msg) {
    if (!element) return;
    element.classList.add('is-invalid');
    const parent = element.closest('.form-group');
    if (parent) {
      let errDiv = parent.querySelector('.field-error');
      if (!errDiv) {
        errDiv = document.createElement('div');
        errDiv.className = 'field-error';
        parent.appendChild(errDiv);
      }
      errDiv.textContent = msg;
      errDiv.style.display = 'block';
    }
  }

  function validateStep(stepNumber) {
    let isValid = true;
    const stepEl = document.querySelector(`.wizard-step[data-step="${stepNumber}"]`);
    if (!stepEl) return true;

    // Clear previous error styles
    stepEl.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
    stepEl.querySelectorAll('.field-error').forEach((el) => { el.style.display = 'none'; });

    // Step 1: School Selection
    if (stepNumber === 1) {
      const school = document.getElementById('school_id');
      if (!school || !school.value) {
        markInvalid(school, 'Please select a school institution.');
        isValid = false;
      }
    }

    // Step 2: Personal Details
    if (stepNumber === 2) {
      const firstName = document.getElementById('first_name');
      const lastName = document.getElementById('last_name');
      const dob = document.getElementById('date_of_birth');
      const email = document.getElementById('email');
      const phone = document.getElementById('phone');

      if (!firstName || firstName.value.trim() === '') {
        markInvalid(firstName, 'First name is required.');
        isValid = false;
      }
      if (!lastName || lastName.value.trim() === '') {
        markInvalid(lastName, 'Last name is required.');
        isValid = false;
      }
      if (!dob || dob.value === '') {
        markInvalid(dob, 'Date of birth is required.');
        isValid = false;
      } else {
        const birthDate = new Date(dob.value);
        const ageDifMs = Date.now() - birthDate.getTime();
        const ageDate = new Date(ageDifMs);
        const age = Math.abs(ageDate.getUTCFullYear() - 1970);
        if (isNaN(age) || age < 18) {
          markInvalid(dob, 'Staff members must be at least 18 years old.');
          isValid = false;
        }
      }

      if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
        markInvalid(email, 'Please enter a valid email address.');
        isValid = false;
      }

      if (!phone || !/^[0-9]{10}$/.test(phone.value.trim())) {
        markInvalid(phone, 'Phone number must contain exactly 10 digits.');
        isValid = false;
      }
    }

    // Step 3: Professional & Role
    if (stepNumber === 3) {
      const dept = document.getElementById('department');
      const role = document.getElementById('role');
      const hireDate = document.getElementById('hire_date');
      const sdms = document.getElementById('sdms_code');

      if (!dept || dept.value.trim() === '') {
        markInvalid(dept, 'Department is required.');
        isValid = false;
      }
      if (!role || !role.value) {
        markInvalid(role, 'Staff role is required.');
        isValid = false;
      }
      if (!hireDate || !hireDate.value) {
        markInvalid(hireDate, 'Anticipated start date is required.');
        isValid = false;
      }
      if (!sdms || sdms.value.trim() === '') {
        markInvalid(sdms, 'SDMS code is mandatory and must be entered before proceeding.');
        isValid = false;
      } else if (!/^\d{10,12}$/.test(sdms.value.trim())) {
        markInvalid(sdms, 'SDMS code must be exactly 10 to 12 numeric digits.');
        isValid = false;
      }
    }

    // Step 4: Profile photo
    if (stepNumber === 4) {
      const profileImg = document.getElementById('profile_image');
      if (!profileImg || !profileImg.files || profileImg.files.length === 0) {
        alert('Please select an official ID card portrait photo.');
        isValid = false;
      }
    }

    // Step 5: Terms declaration
    if (stepNumber === 5) {
      const consent = document.getElementById('terms_acknowledged');
      if (!consent || !consent.checked) {
        alert('You must certify the accuracy of your details and accept the terms to submit your application.');
        isValid = false;
      }
    }

    return isValid;
  }

  function populateReviewSummary() {
    const schoolSel = document.getElementById('school_id');
    const schoolName = schoolSel ? schoolSel.options[schoolSel.selectedIndex]?.text : '';
    const firstName = document.getElementById('first_name')?.value || '';
    const middleName = document.getElementById('middle_name')?.value || '';
    const lastName = document.getElementById('last_name')?.value || '';
    const email = document.getElementById('email')?.value || '';
    const phone = document.getElementById('phone')?.value || '';
    const department = document.getElementById('department')?.value || '';
    const roleSel = document.getElementById('role');
    const roleName = roleSel ? roleSel.options[roleSel.selectedIndex]?.text : '';
    const hireDate = document.getElementById('hire_date')?.value || '';
    const sdmsCode = document.getElementById('sdms_code')?.value?.trim() || '';

    const fullName = [firstName, middleName, lastName].filter(Boolean).join(' ');

    setSummaryText('sum-school', schoolName);
    setSummaryText('sum-name', fullName);
    setSummaryText('sum-email', email);
    setSummaryText('sum-phone', phone);
    setSummaryText('sum-dept', department);
    setSummaryText('sum-role', roleName);
    setSummaryText('sum-hire-date', hireDate);
    setSummaryText('sum-sdms', sdmsCode || 'Not provided');

    // ID Badge Header Preview Fields
    setSummaryText('sum-badge-name', fullName || 'Applicant Name');
    setSummaryText('sum-badge-role', roleName || 'Staff Member');
    setSummaryText('sum-badge-dept', department || 'General');
    setSummaryText('sum-badge-sdms', sdmsCode || 'Not provided');

    // Synchronize Staff Image Preview to Step 5
    const photoPreviewEl = document.getElementById('photo-preview-img');
    const sumPhotoEl = document.getElementById('sum-photo-preview');
    if (photoPreviewEl && sumPhotoEl && photoPreviewEl.src) {
      sumPhotoEl.src = photoPreviewEl.src;
    }
  }

  function setSummaryText(id, text) {
    const el = document.getElementById(id);
    if (el) el.textContent = text || '-';
  }

  // Profile Image Preview & Filename Status
  const photoInput = document.getElementById('profile_image');
  const photoPreview = document.getElementById('photo-preview-img');
  const photoFilename = document.getElementById('photo-filename');
  const uploadBtnLabel = document.getElementById('upload-btn-label');

  if (photoInput && photoPreview) {
    photoInput.addEventListener('change', (e) => {
      const file = e.target.files[0];
      if (file) {
        if (file.size > 5 * 1024 * 1024) {
          alert('Photo size exceeds 5 MB. Please choose a smaller file.');
          photoInput.value = '';
          if (photoFilename) photoFilename.textContent = 'No file selected';
          return;
        }
        if (photoFilename) photoFilename.textContent = `${file.name} (${(file.size / (1024 * 1024)).toFixed(2)} MB)`;
        if (uploadBtnLabel) uploadBtnLabel.textContent = 'Change Photo';
        const reader = new FileReader();
        reader.onload = (evt) => {
          photoPreview.src = evt.target.result;
          const sumPhoto = document.getElementById('sum-photo-preview');
          if (sumPhoto) sumPhoto.src = evt.target.result;
        };
        reader.readAsDataURL(file);
      } else {
        if (photoFilename) photoFilename.textContent = 'No file selected';
      }
    });
  }

  // SDMS Code Input Restriction (Digits only, max 12 digits)
  const sdmsInput = document.getElementById('sdms_code');
  if (sdmsInput) {
    sdmsInput.addEventListener('input', (e) => {
      // Strip any non-digit characters immediately
      let val = e.target.value.replace(/\D/g, '');
      if (val.length > 12) {
        val = val.substring(0, 12);
      }
      e.target.value = val;

      // Auto-clear invalid error when valid 10-12 digits are reached
      if (val.length >= 10 && val.length <= 12) {
        sdmsInput.classList.remove('is-invalid');
        const parent = sdmsInput.closest('.form-group');
        const errDiv = parent ? parent.querySelector('.field-error') : null;
        if (errDiv) errDiv.style.display = 'none';
      }
    });

    sdmsInput.addEventListener('keypress', (e) => {
      // Prevent non-numeric characters from being typed
      if (!/\d/.test(e.key) && !['Backspace', 'ArrowLeft', 'ArrowRight', 'Tab', 'Delete'].includes(e.key)) {
        e.preventDefault();
      }
    });

    // Immediate blur validation: feedback right away if fewer than 10 digits
    sdmsInput.addEventListener('blur', () => {
      const val = sdmsInput.value.trim();
      if (!val) {
        markInvalid(sdmsInput, 'SDMS code is mandatory and must be entered before proceeding.');
      } else if (!/^\d{10,12}$/.test(val)) {
        markInvalid(sdmsInput, `SDMS code must be between 10 and 12 digits (currently ${val.length} digit${val.length === 1 ? '' : 's'}).`);
      }
    });

    // Prevent enter key from skipping validation
    sdmsInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        if (btnNext) btnNext.click();
      }
    });
  }

  // Optional Resume Document Filename Status
  const resumeInput = document.getElementById('doc_resume');
  const resumeFilename = document.getElementById('resume-filename');
  const resumeBtnLabel = document.getElementById('resume-btn-label');
  if (resumeInput) {
    resumeInput.addEventListener('change', (e) => {
      const file = e.target.files[0];
      if (file) {
        if (file.size > 10 * 1024 * 1024) {
          alert('Document size exceeds 10 MB limit.');
          resumeInput.value = '';
          if (resumeFilename) resumeFilename.textContent = 'No document attached';
          return;
        }
        if (resumeFilename) resumeFilename.textContent = `${file.name} (${(file.size / (1024 * 1024)).toFixed(2)} MB)`;
        if (resumeBtnLabel) resumeBtnLabel.textContent = 'Change Document';
      } else {
        if (resumeFilename) resumeFilename.textContent = 'No document attached';
      }
    });
  }

  // Next Button Event Handler
  if (btnNext) {
    btnNext.addEventListener('click', (e) => {
      e.preventDefault();
      if (validateStep(currentStep)) {
        if (currentStep < totalSteps) {
          currentStep++;
          updateWizardUI();
        }
      }
    });
  }

  // Prev Button Event Handler
  if (btnPrev) {
    btnPrev.addEventListener('click', (e) => {
      e.preventDefault();
      if (currentStep > 1) {
        currentStep--;
        updateWizardUI();
      }
    });
  }

  // Stepper Clickable Navigation (allow jumping to earlier completed steps)
  stepperSteps.forEach((indicator) => {
    indicator.addEventListener('click', () => {
      const targetStep = parseInt(indicator.getAttribute('data-step'), 10);
      if (targetStep < currentStep) {
        currentStep = targetStep;
        updateWizardUI();
      }
    });

    // Keyboard navigation (Enter / Space)
    indicator.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        const targetStep = parseInt(indicator.getAttribute('data-step'), 10);
        if (targetStep < currentStep) {
          currentStep = targetStep;
          updateWizardUI();
        }
      }
    });
  });

  // Form Submit Handler
  if (form) {
    form.addEventListener('submit', (e) => {
      // Validate all steps 1 through 5
      for (let s = 1; s <= totalSteps; s++) {
        if (!validateStep(s)) {
          e.preventDefault();
          currentStep = s;
          updateWizardUI();
          return false;
        }
      }
      // If all valid, submission proceeds naturally
      if (btnSubmit) {
        btnSubmit.disabled = true;
        btnSubmit.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Submitting...';
      }
      return true;
    });
  }

  // Tracking Code Copy to Clipboard
  const btnCopyCode = document.getElementById('btn-copy-code');
  const trackingPill = document.getElementById('tracking-pill-text');
  if (btnCopyCode && trackingPill) {
    btnCopyCode.addEventListener('click', async () => {
      const code = trackingPill.textContent.trim();
      try {
        await navigator.clipboard.writeText(code);
        const originalHtml = btnCopyCode.innerHTML;
        btnCopyCode.innerHTML = '<i class="fa-solid fa-check"></i> Copied!';
        btnCopyCode.style.backgroundColor = 'var(--sr-success)';
        btnCopyCode.style.color = '#ffffff';
        btnCopyCode.style.borderColor = 'var(--sr-success)';
        setTimeout(() => {
          btnCopyCode.innerHTML = originalHtml;
          btnCopyCode.style.backgroundColor = '';
          btnCopyCode.style.color = '';
          btnCopyCode.style.borderColor = '';
        }, 2000);
      } catch (err) {
        console.error('Failed to copy tracking code:', err);
      }
    });
  }

  // Initial UI Render
  updateWizardUI();
});
