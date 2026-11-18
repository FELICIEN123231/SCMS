/**
 * SCMS Staff Self-Registration Wizard JavaScript Controller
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
    }

    // Step 4: Profile photo
    if (stepNumber === 4) {
      const profileImg = document.getElementById('profile_image');
      if (!profileImg || !profileImg.files || profileImg.files.length === 0) {
        alert('Please select an ID card portrait photo.');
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
    const lastName = document.getElementById('last_name')?.value || '';
    const email = document.getElementById('email')?.value || '';
    const phone = document.getElementById('phone')?.value || '';
    const department = document.getElementById('department')?.value || '';
    const roleSel = document.getElementById('role');
    const roleName = roleSel ? roleSel.options[roleSel.selectedIndex]?.text : '';
    const hireDate = document.getElementById('hire_date')?.value || '';

    setSummaryText('sum-school', schoolName);
    setSummaryText('sum-name', `${firstName} ${lastName}`);
    setSummaryText('sum-email', email);
    setSummaryText('sum-phone', phone);
    setSummaryText('sum-dept', department);
    setSummaryText('sum-role', roleName);
    setSummaryText('sum-hire-date', hireDate);
  }

  function setSummaryText(id, text) {
    const el = document.getElementById(id);
    if (el) el.textContent = text || '-';
  }

  // Profile Image Preview Handler
  const photoInput = document.getElementById('profile_image');
  const photoPreview = document.getElementById('photo-preview-img');
  if (photoInput && photoPreview) {
    photoInput.addEventListener('change', (e) => {
      const file = e.target.files[0];
      if (file) {
        if (file.size > 5 * 1024 * 1024) {
          alert('Photo size exceeds 5 MB. Please choose a smaller file.');
          photoInput.value = '';
          return;
        }
        const reader = new FileReader();
        reader.onload = (evt) => {
          photoPreview.src = evt.target.result;
        };
        reader.readAsDataURL(file);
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

  // Initial UI Render
  updateWizardUI();
});
