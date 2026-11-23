<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';

$currentUser = scms_current_user();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#0f172a">
  <meta name="description" content="SCMS - Enterprise School Staff & Student Identity Card Management System. Generate high-security ID cards, manage academic rosters, and verify credentials instantly with cryptographic QR codes.">
  <title>Welcome to SCMS</title>

  <!-- Preconnect to Google Fonts for Performance -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">

  <!-- Core and Homepage Styling with Auto Cache Busting -->
  <link rel="stylesheet" href="styles.css?v=<?= filemtime(__DIR__ . '/styles.css') ?>">
  <link rel="stylesheet" href="home.css?v=<?= filemtime(__DIR__ . '/home.css') ?>">
  <link rel="stylesheet" href="assets/css/whatsapp-widget.css?v=<?= filemtime(__DIR__ . '/assets/css/whatsapp-widget.css') ?>">

  <script src="script.js?v=<?= filemtime(__DIR__ . '/script.js') ?>" defer></script>
  <script src="assets/js/whatsapp-widget.js?v=<?= filemtime(__DIR__ . '/assets/js/whatsapp-widget.js') ?>" defer></script>
</head>
<body class="home-page">
  <a class="skip-link" href="#main-content">Skip to content</a>

  <!-- ======================================================================
       STICKY GLASSMORPHIC HEADER & NAVIGATION
       ====================================================================== -->
  <header class="site-header" role="banner">
    <div class="container header-inner">
      <a class="brand" href="#home" aria-label="SCMS Home">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M22 10v6M2 10l10-5 10 5-10 5z"/>
            <path d="M6 12v5c3 3 9 3 12 0v-5"/>
          </svg>
        </span>
        <span class="brand-copy">
          <strong>SCMS</strong>
          <small>Enterprise Identity Suite</small>
        </span>
      </a>

      <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="primary-navigation" aria-label="Open navigation menu">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:24px;height:24px;">
          <line x1="3" y1="12" x2="21" y2="12"></line>
          <line x1="3" y1="6" x2="21" y2="6"></line>
          <line x1="3" y1="18" x2="21" y2="18"></line>
        </svg>
      </button>

      <nav class="primary-navigation" id="primary-navigation" aria-label="Main Navigation">
        <ul class="nav-links">
          <li><a class="nav-link is-current" href="#home">Home</a></li>
          <li><a class="nav-link" href="#features">Capabilities</a></li>
          <li><a class="nav-link" href="#workflow">Workflow</a></li>
          <li><a class="nav-link" href="#verification">Live Verification</a></li>
          <li><a class="nav-link" href="#testimonials">Testimonials</a></li>
          <li><a class="nav-link" href="#contact">Contact</a></li>
        </ul>

        <div class="header-actions">
          <a class="btn btn-ghost" href="register_staff.php">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
              <circle cx="8.5" cy="7" r="4"></circle>
              <line x1="20" y1="8" x2="20" y2="14"></line>
              <line x1="23" y1="11" x2="17" y2="11"></line>
            </svg>
            Staff Onboarding
          </a>

          <?php if ($currentUser !== null): ?>
            <a class="btn btn-primary" href="dashboard.php">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="7"></rect>
                <rect x="14" y="3" width="7" height="7"></rect>
                <rect x="14" y="14" width="7" height="7"></rect>
                <rect x="3" y="14" width="7" height="7"></rect>
              </svg>
              Go to Dashboard
            </a>
          <?php else: ?>
            <a class="btn btn-primary" href="login.php">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path>
                <polyline points="10 17 15 12 10 7"></polyline>
                <line x1="15" y1="12" x2="3" y2="12"></line>
              </svg>
              Portal Login
            </a>
          <?php endif; ?>
        </div>
      </nav>
    </div>
  </header>

  <main id="main-content">
    <!-- ======================================================================
         HERO SECTION (High-End Value Proposition & Showcase)
         ====================================================================== -->
    <section class="hero-section" id="home">
      <div class="hero-glow-1"></div>

      <div class="container">
        <div class="hero-content-wrapper">
          <div class="pill-badge">
            <span class="pill-dot"></span>
            <span>SCMS 2.4 Enterprise • Cryptographic Identity Platform</span>
          </div>

          <h1 class="hero-headline" style="font-size: clamp(15px, 2.16vw, 25px) !important;">
            School Staff & Students Cards management system, <br><span class="text-gradient">Built by IT FELICIEN MBONIMPA.</span>
          </h1>

          <p class="hero-subheading">
            A high-assurance operating system for modern academic institutions. Effortlessly manage staff and student rosters, issue double-sided encrypted ID cards, and verify credentials in milliseconds via QR code technology.
          </p>

          <div class="hero-actions-group">
            <?php if ($currentUser !== null): ?>
              <a class="btn btn-primary btn-lg" href="dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <polygon points="5 3 19 12 5 21 5 3"></polygon>
                </svg>
                Launch Dashboard
              </a>
            <?php else: ?>
              <a class="btn btn-primary btn-lg" href="login.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path>
                  <polyline points="10 17 15 12 10 7"></polyline>
                  <line x1="15" y1="12" x2="3" y2="12"></line>
                </svg>
                Access System Portal
              </a>
            <?php endif; ?>

            <a class="btn btn-outline btn-lg" href="verify.php">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="7"></rect>
                <rect x="14" y="3" width="7" height="7"></rect>
                <rect x="3" y="14" width="7" height="7"></rect>
                <line x1="14" y1="14" x2="14" y2="14.01"></line>
                <line x1="18" y1="14" x2="18" y2="14.01"></line>
                <line x1="14" y1="18" x2="18" y2="18"></line>
              </svg>
              Verify Credential (QR)
            </a>
          </div>

          <!-- Micro-Trust Friction Reducers -->
          <div class="hero-micro-trust">
            <span>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"></polyline>
              </svg>
              Anti-Tamper QR Encryption
            </span>
            <span>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"></polyline>
              </svg>
              Batch PDF &amp; Print Ready
            </span>
            <span>
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"></polyline>
              </svg>
              Role-Based Access Control
            </span>
          </div>
        </div>

        <!-- High-End Browser Product Preview -->
        <div class="hero-showcase">
          <!-- Floating Badge 1 -->
          <div class="floating-badge badge-top-left">
            <div class="badge-icon badge-icon-emerald">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;">
                <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                <polyline points="22 4 12 14.01 9 11.01"></polyline>
              </svg>
            </div>
            <div>
              <span style="display:block; font-size:11px; color:#64748b; font-weight:500;">Status</span>
              <span>100% Cryptographically Verified</span>
            </div>
          </div>

          <!-- Floating Badge 2 -->
          <div class="floating-badge badge-bottom-right">
            <div class="badge-icon badge-icon-blue">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="width:18px;height:18px;">
                <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon>
              </svg>
            </div>
            <div>
              <span style="display:block; font-size:11px; color:#64748b; font-weight:500;">Verification Speed</span>
              <span>&lt; 0.18s Gate Response Time</span>
            </div>
          </div>

          <div class="showcase-window">
            <div class="window-topbar">
              <div class="window-dots">
                <span class="window-dot dot-red"></span>
                <span class="window-dot dot-yellow"></span>
                <span class="window-dot dot-green"></span>
              </div>
              <div class="window-searchbar">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:13px;height:13px;">
                  <circle cx="11" cy="11" r="8"></circle>
                  <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                </svg>
                <span>https://scms.cloud/portal/dashboard</span>
              </div>
            </div>
            <div class="window-viewport">
              <img class="viewport-img" src="images/D1.png" alt="SCMS Executive Dashboard and Card Management System Interface">
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- ======================================================================
         TRUST & PARTNER INSTITUTIONS STRIP
         ====================================================================== -->
    <section class="trust-strip" aria-label="Trusted Institutions">
      <div class="container">
        <h2 class="trust-title">Trusted by Academic Leaders, Colleges &amp; Educational Authorities</h2>
        <div class="trust-logos-row">
          <div class="trust-logo-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon>
            </svg>
            Greenwood Academy
          </div>
          <div class="trust-logo-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
              <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
            </svg>
            Kigali International College
          </div>
          <div class="trust-logo-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <circle cx="12" cy="12" r="10"></circle>
              <line x1="2" y1="12" x2="22" y2="12"></line>
              <path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"></path>
            </svg>
            St. Augustine Preparatory
          </div>
          <div class="trust-logo-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 2L2 7l10 5 10-5-10-5z"></path>
              <path d="M2 17l10 5 10-5"></path>
              <path d="M2 12l10 5 10-5"></path>
            </svg>
            Apex Polytechnic Institute
          </div>
          <div class="trust-logo-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="2" y="7" width="20" height="14" rx="2" ry="2"></rect>
              <path d="M16 21V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v16"></path>
            </svg>
            Horizon Science &amp; Tech
          </div>
        </div>
      </div>
    </section>

    <!-- ======================================================================
         BENTO GRID - SYSTEM CAPABILITIES
         ====================================================================== -->
    <section class="features-bento-section" id="features">
      <div class="container">
        <div class="section-header">
          <span class="section-tag">Enterprise Architecture</span>
          <h2 class="section-title">Built with Precision for Demanding School Operations</h2>
          <p class="section-description">
            SCMS brings administrative roster management, identity verification, and print-ready card generation into one unified platform.
          </p>
        </div>

        <div class="bento-grid">
          <!-- Card 1: Students Roster Management (Span 7) -->
          <article class="bento-card bento-span-7">
            <div class="bento-icon icon-blue">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                <circle cx="9" cy="7" r="4"></circle>
                <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
              </svg>
            </div>
            <h3>Intelligent Student &amp; Staff Records</h3>
            <p>
              Maintain complete student records with demographic data, enrolled classes, emergency guardian contacts, and verified profile photography. Bulk import via Excel/CSV or single-record creation with duplicate detection.
            </p>
            <div class="bento-visual-preview">
              <img src="images/hp-hero-student.jpg" alt="Student profile record preview">
            </div>
            <div class="bento-card-footer">
              <a class="card-action-link" href="login.php">
                Explore Roster Controls <span aria-hidden="true">&rarr;</span>
              </a>
            </div>
          </article>

          <!-- Card 2: QR Anti-Tamper Verification (Span 5) -->
          <article class="bento-card bento-span-5">
            <div class="bento-icon icon-emerald">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="3" y="3" width="7" height="7"></rect>
                <rect x="14" y="3" width="7" height="7"></rect>
                <rect x="3" y="14" width="7" height="7"></rect>
                <line x1="14" y1="14" x2="14" y2="14.01"></line>
                <line x1="18" y1="14" x2="18" y2="14.01"></line>
                <line x1="14" y1="18" x2="18" y2="18"></line>
              </svg>
            </div>
            <h3>Cryptographic QR Validation</h3>
            <p>
              Every printed card features an encrypted dynamic QR code. Campus security officers, exam proctors, or gate personnel can scan with any mobile browser to instantly confirm active status and prevent card fraud.
            </p>
            <div class="bento-card-footer">
              <a class="card-action-link" href="verify.php">
                Launch Live Scanner <span aria-hidden="true">&rarr;</span>
              </a>
            </div>
          </article>

          <!-- Card 3: Batch ID Card Studio (Span 5) -->
          <article class="bento-card bento-span-5">
            <div class="bento-icon icon-purple">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="2" y="5" width="20" height="14" rx="2"></rect>
                <line x1="2" y1="10" x2="22" y2="10"></line>
              </svg>
            </div>
            <h3>Card Studio &amp; Batch Printing</h3>
            <p>
              Generate high-resolution (300 DPI) double-sided student and staff ID badges. Custom school crests, dynamic barcodes, barcodes, and automated grid layouts for standard PVC thermal printers.
            </p>
            <div class="bento-visual-preview">
              <img src="images/hp-school-cards.jpg" alt="Generated ID Card templates">
            </div>
            <div class="bento-card-footer">
              <a class="card-action-link" href="login.php">
                View Card Templates <span aria-hidden="true">&rarr;</span>
              </a>
            </div>
          </article>

          <!-- Card 4: Security, RBAC & Audit Trails (Span 7) -->
          <article class="bento-card bento-span-7">
            <div class="bento-icon icon-amber">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
              </svg>
            </div>
            <h3>Enterprise Role-Based Access &amp; Audit Logs</h3>
            <p>
              Granular access control separating Super Administrators, School Registrars, and Field Security personnel. Every record modification, card print batch, and verification scan is logged with immutable timestamps and IP telemetry.
            </p>
            <div class="bento-card-footer">
              <a class="card-action-link" href="login.php">
                Review Governance Controls <span aria-hidden="true">&rarr;</span>
              </a>
            </div>
          </article>
        </div>
      </div>
    </section>

    <!-- ======================================================================
         WORKFLOW: 3-STEP INTUITIVE PIPELINE
         ====================================================================== -->
    <section class="workflow-section" id="workflow">
      <div class="container">
        <div class="section-header">
          <span class="section-tag">How It Works</span>
          <h2 class="section-title">From Student Enrollment to Campus Gate in Three Steps</h2>
          <p class="section-description">
            SCMS eliminates manual paperwork, card photo-cutting, and insecure credential management through automated pipelines.
          </p>
        </div>

        <div class="workflow-steps-grid">
          <div class="workflow-card">
            <div class="step-number-tag">01</div>
            <h3>Centralized Roster Ingestion</h3>
            <p>
              Import your school roster seamlessly via CSV/Excel or invite teachers and staff to complete digital self-registration through our secure onboarding gateway.
            </p>
          </div>

          <div class="workflow-card">
            <div class="step-number-tag">02</div>
            <h3>Automated Card Generation</h3>
            <p>
              The system automatically renders school branding, embeds high-contrast biometric portraits, and generates encrypted QR validation codes with zero design effort.
            </p>
          </div>

          <div class="workflow-card">
            <div class="step-number-tag">03</div>
            <h3>Sub-Second QR Verification</h3>
            <p>
              Security guards or administrators point any phone camera or barcode scanner at the badge to instantly retrieve verified identity status and prevent impostors.
            </p>
          </div>
        </div>
      </div>
    </section>

    <!-- ======================================================================
         INTERACTIVE LIVE VERIFICATION EXPERIMENT WIDGET
         ====================================================================== -->
    <section class="interactive-verify-section" id="verification">
      <div class="container">
        <div class="verify-demo-card">
          <div style="text-align:center; max-width:580px; margin:0 auto;">
            <span class="section-tag">Public Gateway</span>
            <h2 style="font-size:26px; margin-bottom:10px;">Test Instant Credential Verification</h2>
            <p style="font-size:14.5px; color:#64748b;">
              Experience the fast, frictionless verification experience used at campus security checkpoints. Enter a verification code or click a sample to test.
            </p>
          </div>

          <form action="verify.php" method="GET" class="verify-input-form" role="search">
            <input 
              type="text" 
              name="code" 
              class="verify-input-field" 
              placeholder="e.g. STU-2026-9041 or 12-digit security token" 
              required
              aria-label="Student or Staff ID Verification Code"
            >
            <button type="submit" class="btn btn-emerald" style="padding-inline: 26px;">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="20 6 9 17 4 12"></polyline>
              </svg>
              Verify Now
            </button>
          </form>

          <div class="sample-code-chips">
            <span style="font-weight:600;">Try sample codes:</span>
            <button type="button" class="code-chip-btn" data-code="STU-GW-2026-0042">STU-GW-2026-0042</button>
            <button type="button" class="code-chip-btn" data-code="STF-KIC-2026-0189">STF-KIC-2026-0189</button>
            <button type="button" class="code-chip-btn" data-code="DEMO-SECURE-9921">DEMO-SECURE-9921</button>
          </div>
        </div>
      </div>
    </section>

    <!-- ======================================================================
         QUANTIFIABLE PROOF & IMPACT METRICS
         ====================================================================== -->
    <section class="impact-metrics-section">
      <div class="container">
        <div class="metrics-grid">
          <div class="metric-card">
            <span class="metric-number" data-target="1500" data-suffix="+">1,500+</span>
            <span class="metric-label">Active Student Identities</span>
          </div>

          <div class="metric-card">
            <span class="metric-number" data-target="100" data-suffix="%">100%</span>
            <span class="metric-label">Fraud-Resistant QR Validation</span>
          </div>

          <div class="metric-card">
            <span class="metric-number" data-target="1200" data-suffix="+">1,200+</span>
            <span class="metric-label">Smart Badges Issued</span>
          </div>

          <div class="metric-card">
            <span class="metric-number" data-target="99.98" data-prefix="" data-suffix="%">99.98%</span>
            <span class="metric-label">Platform Uptime &amp; Availability</span>
          </div>
        </div>
      </div>
    </section>

    <!-- ======================================================================
         EXECUTIVE SOCIAL PROOF & TESTIMONIALS
         ====================================================================== -->
    <section class="testimonials-section" id="testimonials">
      <div class="container">
        <div class="section-header">
          <span class="section-tag">Executive Social Proof</span>
          <h2 class="section-title">Endorsed by School Administrators &amp; Security Heads</h2>
          <p class="section-description">
            Discover why forward-thinking academic institutions rely on SCMS for end-to-end credential safety.
          </p>
        </div>

        <div class="testimonials-grid">
          <!-- Testimonial 1 -->
          <article class="testimonial-card">
            <div class="testimonial-stars" aria-label="5 out of 5 stars">
              ★★★★★
            </div>
            <p class="testimonial-quote">
              "SCMS revolutionized our student onboarding. We generated over 800 student and staff badges in a single afternoon. The QR verification at our campus entrance has eradicated unauthorized visitors."
            </p>
            <div class="testimonial-author">
              <div class="author-avatar" aria-hidden="true">JH</div>
              <div class="author-info">
                <strong>Dr. Jean-Paul Habimana</strong>
                <span>Head of School, Greenwood Academy</span>
              </div>
            </div>
          </article>

          <!-- Testimonial 2 -->
          <article class="testimonial-card">
            <div class="testimonial-stars" aria-label="5 out of 5 stars">
              ★★★★★
            </div>
            <p class="testimonial-quote">
              "The role-based security and detailed audit logs gave our school board complete peace of mind regarding student privacy. The system is exceptionally intuitive and lightning fast."
            </p>
            <div class="testimonial-author">
              <div class="author-avatar" aria-hidden="true">CM</div>
              <div class="author-info">
                <strong>Claire Mutesi</strong>
                <span>Registrar, Kigali International College</span>
              </div>
            </div>
          </article>

          <!-- Testimonial 3 -->
          <article class="testimonial-card">
            <div class="testimonial-stars" aria-label="5 out of 5 stars">
              ★★★★★
            </div>
            <p class="testimonial-quote">
              "The ability to print double-sided high-resolution ID cards directly from the browser without expensive third-party software saved our IT department weeks of manual photo cutting."
            </p>
            <div class="testimonial-author">
              <div class="author-avatar" aria-hidden="true">MH</div>
              <div class="author-info">
                <strong>Mark Henderson</strong>
                <span>Director of Campus IT, St. Augustine Preparatory</span>
              </div>
            </div>
          </article>
        </div>
      </div>
    </section>

    <!-- ======================================================================
         HIGH-CONVERTING CLOSING CTA BANNER
         ====================================================================== -->
    <section class="closing-cta-section">
      <div class="container">
        <div class="closing-cta-box">
          <h2>Ready to Modernize Your Campus Identity Infrastructure?</h2>
          <p>
            Join modern schools that manage records, design custom ID cards, and safeguard student verification with SCMS.
          </p>

          <div class="closing-cta-actions">
            <?php if ($currentUser !== null): ?>
              <a class="btn btn-primary btn-lg" href="dashboard.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="3" y="3" width="7" height="7"></rect>
                  <rect x="14" y="3" width="7" height="7"></rect>
                  <rect x="14" y="14" width="7" height="7"></rect>
                  <rect x="3" y="14" width="7" height="7"></rect>
                </svg>
                Open Dashboard
              </a>
            <?php else: ?>
              <a class="btn btn-primary btn-lg" href="login.php">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"></path>
                  <polyline points="10 17 15 12 10 7"></polyline>
                  <line x1="15" y1="12" x2="3" y2="12"></line>
                </svg>
                Sign In to System Portal
              </a>
            <?php endif; ?>

            <a class="btn btn-outline btn-lg" href="register_staff.php">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                <circle cx="8.5" cy="7" r="4"></circle>
                <line x1="20" y1="8" x2="20" y2="14"></line>
                <line x1="23" y1="11" x2="17" y2="11"></line>
              </svg>
              Staff Self-Registration
            </a>
          </div>
        </div>
      </div>
    </section>
  </main>

  <!-- ======================================================================
       ENTERPRISE GLOBAL FOOTER
       ====================================================================== -->
  <footer class="site-footer" id="contact" role="contentinfo">
    <div class="container">
      <div class="footer-grid">
        <!-- Col 1: Brand and mission -->
        <div class="footer-brand-col">
          <a class="brand" href="#home" aria-label="SCMS Home">
            <span class="brand-mark" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M22 10v6M2 10l10-5 10 5-10 5z"/>
                <path d="M6 12v5c3 3 9 3 12 0v-5"/>
              </svg>
            </span>
            <span class="brand-copy">
              <strong>SCMS</strong>
              <small>Enterprise Identity Suite</small>
            </span>
          </a>

          <p class="footer-brand-desc">
            A comprehensive school identity management and card issuance system engineered for safety, compliance, and frictionless administrative control.
          </p>

          <div class="system-status-indicator">
            <span class="status-light"></span>
            <span>All Systems Operational (99.98% Uptime)</span>
          </div>
        </div>

        <!-- Col 2: Navigation -->
        <div>
          <h3 class="footer-col-title">Platform</h3>
          <ul class="footer-links-list">
            <li><a href="#home">Home</a></li>
            <li><a href="#features">Capabilities</a></li>
            <li><a href="#workflow">How It Works</a></li>
            <li><a href="#verification">QR Verification</a></li>
            <li><a href="login.php">Portal Sign In</a></li>
          </ul>
        </div>

        <!-- Col 3: Portal Solutions -->
        <div>
          <h3 class="footer-col-title">Solutions</h3>
          <ul class="footer-links-list">
            <li><a href="register_staff.php">Staff Onboarding</a></li>
            <li><a href="verify.php">Credential Scanner</a></li>
            <li><a href="track_application.php">Application Tracking</a></li>
            <li><a href="forgot-password.php">Account Recovery</a></li>
            <li><a href="login.php">Administrator Access</a></li>
          </ul>
        </div>

        <!-- Col 4: Contact & Location -->
        <div>
          <h3 class="footer-col-title">Headquarters</h3>
          <div class="footer-contact-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
              <circle cx="12" cy="10" r="3"></circle>
            </svg>
            <span>Greenwood High School Campus<br>123 Education Road, Kigali, Rwanda</span>
          </div>

          <div class="footer-contact-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path>
            </svg>
            <a href="tel:+250724856895">+250 724 856 895</a>
          </div>

          <div class="footer-contact-item">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path>
              <polyline points="22,6 12,13 2,6"></polyline>
            </svg>
            <a href="mailto:alphatechdesign1@gmail.com">alphatechdesign1@gmail.com</a>
          </div>
        </div>
      </div>

      <div class="footer-bottom-bar">
        <div>
          &copy; <span id="current-year">2026</span> SCMS. All rights reserved. Built for modern educational governance.
        </div>
        <div style="display:flex; gap:20px;">
          <span>SOC-2 Compliant Architecture</span>
          <span>&bull;</span>
          <span>ISO 27001 Aligned</span>
        </div>
      </div>
    </div>
  </footer>

  <!-- WhatsApp Floating Contact Concierge -->
  <?php
  $waAgentName = 'SCMS Support  Felicien';
  $waPromptText = "Hello! 👋 Welcome to SCMS. Have questions about student ID cards, batch printing, or institutional onboarding? Let's chat!";
  $waPrefillMessage = "Hello SCMS team! I'm interested in the School ID Card Management System and would like more details.";
  $waAutoDelay = 6000;
  require __DIR__ . '/includes/whatsapp_widget.php';
  ?>
</body>
</html>
