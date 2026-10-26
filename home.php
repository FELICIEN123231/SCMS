<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102a43">
  <meta name="description" content="A simple, secure home for school staff and student identity cards.">
  <title>SCMS | School ID Card Management</title>
  <link rel="stylesheet" href="styles.css">
  <script src="script.js" defer></script>
</head>
<body>
  <a class="skip-link" href="#main-content">Skip to content</a>

  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="#home" aria-label="SCMS home">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 40 40" fill="none">
            <path d="M20 4 35 12.5v15L20 36 5 27.5v-15L20 4Z" fill="currentColor" opacity=".15"/>
            <path d="M12 27V14h3.2l4.8 6.2 4.8-6.2H28v13h-3.5v-7.5L20 25l-4.5-5.5V27H12Z" fill="currentColor"/>
          </svg>
        </span>
        <span class="brand-copy"><strong>SCMS</strong><small>School ID management</small></span>
      </a>

      <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="primary-navigation">
        <span class="sr-only">Open navigation menu</span>
        <span></span><span></span><span></span>
      </button>

      <nav class="primary-navigation" id="primary-navigation" aria-label="Main navigation">
        <a href="#home">Home</a>
        <a href="#features">Features</a>
        <a href="#about">About</a>
        <a href="#contact">Contact</a>
        <a class="nav-signin" href="login.php">Sign in <span aria-hidden="true">↗</span></a>
      </nav>
    </div>
  </header>

  <main id="main-content">
    <section class="hero section-shell" id="home">
      <div class="container hero-grid">
        <div class="hero-copy">
          <span class="eyebrow"><span class="eyebrow-dot"></span> One school. One trusted identity.</span>
          <h1>Every school identity, <span>in one place.</span></h1>
          <p class="hero-description">A clearer, more organized way to manage student and staff ID cards. Keep school identities easy to issue, ready to print, and simple to verify.</p>
          <div class="hero-actions">
            <a class="button button-primary" href="login.php">Sign in to your account <span aria-hidden="true">→</span></a>
            <a class="button button-secondary" href="verify.php">
              <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M10 2.5 3.5 5v4.2c0 4.1 2.8 7.4 6.5 8.3 3.7-.9 6.5-4.2 6.5-8.3V5L10 2.5Zm3.1 5.7-3.6 4.1a.8.8 0 0 1-1.2 0l-1.6-1.7 1.2-1.1 1 1.1 3-3.4 1.2 1Z"/></svg>
              Verify an ID
            </a>
          </div>
          <div class="hero-note"><span class="note-check" aria-hidden="true">✓</span> A dedicated home for your school community</div>
        </div>

        <div class="hero-art" aria-label="Illustration of a school identity card">
          <div class="art-orbit orbit-one"></div>
          <div class="art-orbit orbit-two"></div>
          <div class="art-spark spark-one" aria-hidden="true">✳</div>
          <div class="art-spark spark-two" aria-hidden="true">✳</div>
          <div class="id-card">
            <div class="id-card-top">
              <span class="mini-school-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none"><path d="M12 2 22 7.5v9L12 22 2 16.5v-9L12 2Z" fill="currentColor"/><path d="M7 16V8h2l3 4 3-4h2v8h-2v-4.5L12 15l-3-3.5V16H7Z" fill="#fff"/></svg>
              </span>
              <span><strong>SCHOOL ID</strong><small>IDENTITY CARD</small></span>
              <span class="card-chip">SCMS</span>
            </div>
            <div class="id-card-content">
              <div class="portrait-placeholder" aria-hidden="true">
                <svg viewBox="0 0 72 82" fill="none"><circle cx="36" cy="27" r="15" fill="#BCDAD7"/><path d="M9 78c1-19 11-30 27-30s26 11 27 30" fill="#BCDAD7"/><path d="M21 28c0-10 6-17 15-17 8 0 14 6 15 15-5-1-10-4-13-8-4 5-10 8-17 10Z" fill="#355B67"/></svg>
              </div>
              <div class="card-person">
                <span class="card-label">CARDHOLDER</span>
                <strong>Student or staff name</strong>
                <span class="card-label card-label-spaced">SCHOOL ID</span>
                <span class="card-number">SC-000000</span>
              </div>
            </div>
            <div class="id-card-bottom">
              <span><i></i> SCHOOL COMMUNITY</span>
              <span>IDENTITY • BELONGING</span>
            </div>
          </div>
          <div class="floating-tag tag-print"><span class="tag-icon" aria-hidden="true">▤</span><span><strong>Ready to print</strong><small>Cards in one place</small></span></div>
          <div class="floating-tag tag-verified"><span class="verified-icon" aria-hidden="true">✓</span><span><strong>Quick verification</strong><small>Confidence at a glance</small></span></div>
        </div>
      </div>
      <div class="hero-bottom-line" aria-hidden="true"></div>
    </section>

    <section class="features-section section-space" id="features">
      <div class="container">
        <div class="section-heading">
          <span class="eyebrow">Built around your school</span>
          <h2>The essentials, <span>made simpler.</span></h2>
          <p>Bring everyday identity-card tasks together in one organized experience.</p>
        </div>
        <div class="feature-grid">
          <article class="feature-card">
            <div class="feature-icon icon-teal" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none"><path d="M16 20v-1.7a3.3 3.3 0 0 0-3.3-3.3H6.3A3.3 3.3 0 0 0 3 18.3V20m6.5-8a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm6-7.7a4 4 0 0 1 0 7.7m1.2 4.7h1a3.3 3.3 0 0 1 3.3 3.3V20" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
            </div>
            <h3>Student management</h3>
            <p>Keep student identity details organized and easy to find when it is time to issue a card.</p>
            <a href="login.php" class="feature-link">Explore student records <span aria-hidden="true">→</span></a>
          </article>
          <article class="feature-card">
            <div class="feature-icon icon-blue" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 10.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M18 5h3m-1.5-1.5v3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
            </div>
            <h3>Staff management</h3>
            <p>Make staff IDs part of the same consistent, school-wide identity workflow.</p>
            <a href="login.php" class="feature-link">Explore staff records <span aria-hidden="true">→</span></a>
          </article>
          <article class="feature-card">
            <div class="feature-icon icon-amber" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none"><path d="M7 3h8l5 5v13H7V3Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M15 3v5h5M10 13h7m-7 4h7M3 7v14h12" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </div>
            <h3>Simple ID printing</h3>
            <p>Prepare student and staff identity cards for printing from a central, consistent system.</p>
            <a href="login.php" class="feature-link">Get started <span aria-hidden="true">→</span></a>
          </article>
          <article class="feature-card">
            <div class="feature-icon icon-purple" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none"><path d="M4 4h6v6H4V4Zm10 0h6v6h-6V4ZM4 14h6v6H4v-6Zm11-1v3h2v-2h3v-2h-5v1Zm-1 4h2v3h-2v-3Zm5 1h2v2h-2v-2Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
            </div>
            <h3>QR ID verification</h3>
            <p>Give visitors a clear path to check an ID through the public verification page.</p>
            <a href="verify.php" class="feature-link">Verify an ID <span aria-hidden="true">→</span></a>
          </article>
        </div>
      </div>
    </section>

    <section class="about-section section-space" id="about">
      <div class="container about-grid">
        <div class="about-visual" aria-hidden="true">
          <div class="about-shape shape-back"></div>
          <div class="about-shape shape-front">
            <div class="about-emblem">
              <svg viewBox="0 0 72 72" fill="none"><path d="M36 5 64 21v30L36 67 8 51V21L36 5Z" fill="#DDF2EE"/><path d="M22 48V24h6l8 10 8-10h6v24h-7V35l-7 9-7-9v13h-7Z" fill="#157A78"/></svg>
            </div>
            <span class="about-card-line line-long"></span>
            <span class="about-card-line line-short"></span>
            <span class="about-card-line line-medium"></span>
            <div class="about-card-badge">SCHOOL COMMUNITY</div>
          </div>
          <span class="about-decoration deco-one"></span>
          <span class="about-decoration deco-two"></span>
        </div>
        <div class="about-copy">
          <span class="eyebrow">About the system</span>
          <h2>Better organized IDs.<br><span>Stronger school connections.</span></h2>
          <p>School identity cards do more than identify a person. They help students and staff feel part of a community. SCMS is designed to make the work behind those cards more organized—from keeping records together to making verification straightforward.</p>
          <p>Whether supporting primary or secondary education, a school needs a clear, dependable way to manage the identities of its community.</p>
          <a class="text-link" href="#contact">Talk to your school team <span aria-hidden="true">→</span></a>
        </div>
      </div>
    </section>

    <section class="contact-section" id="contact">
      <div class="container contact-panel">
        <div class="contact-copy">
          <span class="eyebrow eyebrow-light">Here to help</span>
          <h2>Need help with a school ID?</h2>
          <p>For account access, card questions, or help verifying an ID, please contact your school administration.</p>
        </div>
        <a class="button button-light" href="verify.php">Go to ID verification <span aria-hidden="true">→</span></a>
        <div class="contact-decoration" aria-hidden="true"></div>
      </div>
    </section>
  </main>

  <footer class="site-footer">
    <div class="container footer-main">
      <a class="brand footer-brand" href="#home" aria-label="SCMS home">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 40 40" fill="none"><path d="M20 4 35 12.5v15L20 36 5 27.5v-15L20 4Z" fill="currentColor" opacity=".15"/><path d="M12 27V14h3.2l4.8 6.2 4.8-6.2H28v13h-3.5v-7.5L20 25l-4.5-5.5V27H12Z" fill="currentColor"/></svg>
        </span>
        <span class="brand-copy"><strong>SCMS</strong><small>School ID management</small></span>
      </a>
      <p class="footer-message">A simpler way to manage school identities.</p>
      <nav class="footer-links" aria-label="Footer navigation">
        <a href="#features">Features</a>
        <a href="#about">About</a>
        <a href="#contact">Contact</a>
        <a href="login.php">Sign in</a>
        <a href="verify.php">Verify ID</a>
      </nav>
    </div>
    <div class="container footer-bottom">
      <span>© <span id="current-year">2026</span> SCMS. School community, connected.</span>
      <a href="#home">Back to top ↑</a>
    </div>
  </footer>
</body>
</html>
