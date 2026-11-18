/**
 * SCMS Staff Self-Registration Wizard JavaScript Controller
 * (Staff Directory & Onboarding - No Login Credentials Required)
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

    // Control navigation buttons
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

  function validateCurrentStep() {
    let isValid = true;
    const currentStepEl = document.querySelector(`.wizard-step[data-step="${currentStep}"]`);
    if (!currentStepEl) return true;

    // Clear previous visual invalid markers
    currentStepEl.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));

    // Step 1: Institutional & Identity
    if (currentStep === 1) {
      const school = document.getElementById('school_id');
      const nationalId = document.getElementById('national_id_number');
      const nationality = document.getElementById('nationality');

      if (!school || !school.value) {
        markInvalid(school, 'Please select a school institution.');
        isValid = false;
      }

      if (!nationalId || nationalId.value.trim() === '') {
        markInvalid(nationalId, 'National ID or Passport number is required.');
        isValid = false;
      }

      if (!nationality || nationality.value.trim() === '') {
        markInvalid(nationality, 'Nationality is required.');
        isValid = false;
      }
    }

    // Step 2: Personal Profile & Contact
    if (currentStep === 2) {
      const firstName = document.getElementById('first_name');
      const lastName = document.getElementById('last_name');
      const dob = document.getElementById('date_of_birth');
      const email = document.getElementById('email');
      const phone = document.getElementById('phone');
      const address = document.getElementById('address');
      const city = document.getElementById('city');
      const emergName = document.getElementById('emergency_name');
      const emergPhone = document.getElementById('emergency_phone');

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
        if (age < 18) {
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

      if (!address || address.value.trim() === '') {
        markInvalid(address, 'Residential address is required.');
        isValid = false;
      }

      if (!city || city.value.trim() === '') {
        markInvalid(city, 'City is required.');
        isValid = false;
      }

      if (!emergName || emergName.value.trim() === '') {
        markInvalid(emergName, 'Emergency contact name is required.');
        isValid = false;
      }

      if (!emergPhone || !/^[0-9]{10}$/.test(emergPhone.value.trim())) {
        markInvalid(emergPhone, 'Emergency phone must be exactly 10 digits.');
        isValid = false;
      }
    }

    // Step 3: Professional & Employment
    if (currentStep === 3) {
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

    // Step 4: Documents & Photo
    if (currentStep === 4) {
      const profileImg = document.getElementById('profile_image');
      const nationalIdDoc = document.getElementById('doc_national_id');
      const academicDoc = document.getElementById('doc_academic_cert');

      if (!profileImg || !profileImg.files || profileImg.files.length === 0) {
        alert('Please select an ID card portrait photo.');
        isValid = false;
      }

      if (!nationalIdDoc || !nationalIdDoc.files || nationalIdDoc.files.length === 0) {
        alert('Please upload a National ID / Passport scan.');
        isValid = false;
      }

      if (!academicDoc || !academicDoc.files || academicDoc.files.length === 0) {
        alert('Please upload your highest academic degree or qualification certificate.');
        isValid = false;
      }
    }

    return isValid;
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

  function populateReviewSummary() {
    const schoolSel = document.getElementById('school_id');
    const schoolName = schoolSel ? schoolSel.options[schoolSel.selectedIndex]?.text : '';
    const nationalId = document.getElementById('national_id_number')?.value || '';
    const firstName = document.getElementById('first_name')?.value || '';
    const lastName = document.getElementById('last_name')?.value || '';
    const email = document.getElementById('email')?.value || '';
    const phone = document.getElementById('phone')?.value || '';
    const department = document.getElementById('department')?.value || '';
    const roleSel = document.getElementById('role');
    const roleName = roleSel ? roleSel.options[roleSel.selectedIndex]?.text : '';
    const hireDate = document.getElementById('hire_date')?.value || '';

    setSummaryText('sum-school', schoolName);
    setSummaryText('sum-national-id', nationalId);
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

  // File Upload Document Pickers Display
  ['doc_national_id', 'doc_academic_cert', 'doc_resume'].forEach((fieldId) => {
    const fileInput = document.getElementById(fieldId);
    if (fileInput) {
      fileInput.addEventListener('change', (e) => {
        const file = e.target.files[0];
        const pill = document.getElementById(`${fieldId}-pill`);
        const label = document.getElementById(`${fieldId}-name`);
        if (file && pill && label) {
          label.textContent = `${file.name} (${(file.size / 1024 / 1024).toFixed(2)} MB)`;
          pill.classList.add('active');
        }
      });
    }
  });

  // Asynchronous Email Availability Checking
  const emailInput = document.getElementById('email');
  if (emailInput) {
    emailInput.addEventListener('blur', () => {
      const val = emailInput.value.trim();
      if (!val) return;
      fetch(`api/check_registration_field.php?field=email&value=${encodeURIComponent(val)}`)
        .then((res) => res.json())
        .then((data) => {
          if (!data.available) {
            markInvalid(emailInput, data.message);
          }
        })
        .catch(() => {});
    });
  }

  // Next / Back Button Event Handlers
  if (btnNext) {
    btnNext.addEventListener('click', () => {
      if (validateCurrentStep()) {
        if (currentStep < totalSteps) {
          currentStep++;
          updateWizardUI();
        }
      }
    });
  }

  if (btnPrev) {
    btnPrev.addEventListener('click', () => {
      if (currentStep > 1) {
        currentStep--;
        updateWizardUI();
      }
    });
  }

  // Final Form Submit Validation
  if (form) {
    form.addEventListener('submit', (e) => {
      const consent = document.getElementById('terms_acknowledged');
      if (consent && !consent.checked) {
        e.preventDefault();
        alert('You must certify the accuracy of your details and accept the terms to submit your application.');
        return false;
      }
    });
  }

  updateWizardUI();
});
