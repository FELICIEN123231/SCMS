<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#ffffff">
  <meta name="description" content="Manage school staff and student identity cards securely with SCMS.">
  <title>School Staff &amp; Student ID Card System | SCMS</title>
  <link rel="stylesheet" href="styles.css">
  <script src="script.js" defer></script>
</head>
<body class="home-page">
  <a class="skip-link" href="#main-content">Skip to content</a>

  <header class="site-header">
    <div class="container header-inner">
      <a class="brand" href="#home" aria-label="SCMS home">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 52 48" fill="none">
            <path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/>
            <path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/>
            <path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
            <circle cx="5" cy="30" r="2.5" fill="currentColor"/>
          </svg>
        </span>
        <span class="brand-copy"><strong>SCMS</strong><small>School Staff &amp; Student ID Card System</small></span>
      </a>

      <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="primary-navigation" aria-label="Open navigation menu">
        <span class="sr-only">Toggle navigation menu</span>
        <span></span><span></span><span></span>
      </button>

      <nav class="primary-navigation" id="primary-navigation" aria-label="Main navigation">
        <a class="is-current" href="#home">Home</a>
        <a href="#about">About</a>
        <a href="#features">Features</a>
        <a href="#how-it-works">How It Works</a>
        <a href="#contact">Contact</a>
        <a class="nav-login" href="login.php">
          <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 10a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM2.5 18a6.5 6.5 0 0 1 13 0h-13Z"/></svg>
          Login
        </a>
        <a class="nav-register" href="register_staff.php">
          <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M7 9a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Zm-6 9a6 6 0 0 1 12 0H1Zm15-9V6h-2V4h2V2h2v2h2v2h-2v3h-2Z"/></svg>
          Staff Onboarding
        </a>
      </nav>
    </div>
  </header>

  <main id="main-content">
    <section class="hero" id="home">
      <img class="hero-photo" src="images/hp-hero-student.jpg" alt="">
      <div class="hero-shade" aria-hidden="true"></div>
      <div class="container hero-inner">
        <div class="hero-copy">
          <span class="eyebrow">Smart <i></i> Secure <i></i> Reliable</span>
          <h1>School Staff and Student<br class="desktop-break"> ID Card Management System</h1>
          <p>Easily manage student and staff records, generate secure<br class="desktop-break"> ID cards, and verify identities using QR codes.</p>
          <div class="hero-actions">
            <a class="button button-primary" href="login.php">
              <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 10a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM2.5 18a6.5 6.5 0 0 1 13 0h-13Z"/></svg>
              Get Started
            </a>
            <a class="button button-outline" href="verify.php">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4z"/><path d="M14 14h2v2h-2zm4 0h2v2h-2zm-4 4h2v2h-2zm4 0h2v2h-2z"/></svg>
              Verify ID
            </a>
          </div>
        </div>
      </div>
    </section>

    <section class="features-section" id="features" aria-label="System features">
      <div class="container feature-grid">
        <article class="feature-card">
          <div class="feature-icon feature-blue" aria-hidden="true">
            <svg viewBox="0 0 32 32" fill="currentColor"><path d="M2 10 16 3l14 7-14 7L2 10Zm4 4 10 5 10-5v8l-10 6L6 22v-8Zm-2-2v9l2 1v-9l-2-1Z"/></svg>
          </div>
          <h2>Students</h2>
          <p>Register and manage<br> student profiles with ease.</p>
        </article>
        <article class="feature-card">
          <div class="feature-icon feature-green" aria-hidden="true">
            <svg viewBox="0 0 32 32" fill="currentColor"><circle cx="12" cy="10" r="5"/><circle cx="23" cy="12" r="4"/><path d="M2 27v-2a10 10 0 0 1 20 0v2H2Zm20-10a8 8 0 0 1 8 8v2h-6v-2a12 12 0 0 0-3-8Z"/></svg>
          </div>
          <h2>School Staff</h2>
          <p>Manage teachers and<br> employees efficiently.</p>
        </article>
        <article class="feature-card">
          <div class="feature-icon feature-purple" aria-hidden="true">
            <svg viewBox="0 0 32 32" fill="currentColor"><rect x="3" y="6" width="26" height="20" rx="3"/><circle cx="11" cy="14" r="3" fill="white"/><path d="M6 22c.5-3 2-4.5 5-4.5s4.5 1.5 5 4.5H6Zm12-8h8v2h-8zm0 5h8v2h-8z" fill="white"/></svg>
          </div>
          <h2>ID Cards</h2>
          <p>Create and print<br> identification cards.</p>
        </article>
        <a href="verify.php" class="feature-card feature-card-interactive" style="text-decoration:none;color:inherit;cursor:pointer;">
          <div class="feature-icon feature-orange" aria-hidden="true">
            <svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M4 4h9v9H4zM19 4h9v9h-9zM4 19h9v9H4z"/><path d="M19 19h3v3h-3zm6 0h3v3h-3zm-6 6h3v3h-3zm6 0h3v3h-3z"/></svg>
          </div>
          <h2>QR Verification</h2>
          <p>Check the validity of cards<br> instantly.</p>
        </a>
      </div>
    </section>

    <section class="about-section" id="about">
      <div class="container about-grid">
        <img class="about-photo" src="images/hp-school-cards.jpg" alt="Student and staff identity cards displayed in front of a school">
        <div class="about-copy" id="how-it-works">
          <span class="section-label">About Us</span>
          <h2>Secure Identity. Better<br> School Management.</h2>
          <p>Our School Staff and Student ID Card Management System is designed to simplify the way schools manage their students and staff. The system provides a secure, efficient, and easy-to-use platform for generating ID cards, tracking records, and verifying identities using QR codes.</p>
          <ul>
            <li>Supports both primary and secondary education</li>
            <li>Secure and reliable data management</li>
            <li>Easy card generation and printing</li>
            <li>Fast and accurate QR code verification</li>
          </ul>
          <a class="button button-primary about-button" href="login.php">Learn More <span aria-hidden="true">→</span></a>
        </div>
      </div>
    </section>

    <section class="proof-section" aria-labelledby="proof-title">
      <div class="container proof-grid">
        <div class="proof-copy">
          <span class="section-label">Why Choose Us</span>
          <h2 id="proof-title">Trusted by Schools,<br> Built for the Future</h2>
          <p>We provide a modern and secure solution that helps schools save time, reduce manual work, and improve identity management for students and staff.</p>
          <a class="button button-outline proof-button" href="#features">Explore Features <span aria-hidden="true">→</span></a>
        </div>
        <div class="proof-stat">
          <svg class="stat-blue" viewBox="0 0 40 40" fill="currentColor" aria-hidden="true"><circle cx="15" cy="12" r="7"/><circle cx="29" cy="14" r="6"/><path d="M2 35v-3a13 13 0 0 1 26 0v3H2Zm25-16a11 11 0 0 1 11 11v5h-7v-3a16 16 0 0 0-4-11Z"/></svg>
          <strong>1,500+</strong><span>Students Managed</span>
        </div>
        <div class="proof-stat">
          <svg class="stat-green" viewBox="0 0 40 40" fill="currentColor" aria-hidden="true"><circle cx="15" cy="12" r="7"/><circle cx="29" cy="14" r="6"/><path d="M2 35v-3a13 13 0 0 1 26 0v3H2Zm25-16a11 11 0 0 1 11 11v5h-7v-3a16 16 0 0 0-4-11Z"/></svg>
          <strong>120+</strong><span>Staff Managed</span>
        </div>
        <div class="proof-stat">
          <svg class="stat-purple" viewBox="0 0 40 40" fill="currentColor" aria-hidden="true"><rect x="3" y="7" width="34" height="26" rx="4"/><path d="M11 15h6v6h-6zm-2 11c.4-2.2 1.5-3.4 3-3.4s2.6 1.2 3 3.4H9Zm11-10h11v2H20zm0 6h11v2H20z" fill="white"/></svg>
          <strong>1,200+</strong><span>Cards Issued</span>
        </div>
        <div class="proof-stat">
          <svg class="stat-orange" viewBox="0 0 40 40" fill="currentColor" aria-hidden="true"><path d="M20 2 36 8v11c0 9-6 15-16 19C10 34 4 28 4 19V8l16-6Z"/><path d="m20 10 2.5 6 6 .5-4.5 4 1.5 6-5.5-3-5.5 3 1.5-6-4.5-4 6-.5L20 10Z" fill="white"/></svg>
          <strong>100%</strong><span>Secure &amp; Reliable</span>
        </div>
      </div>
    </section>
  </main>

  <footer class="site-footer" id="contact">
    <div class="container footer-main">
      <div class="footer-brand-column">
        <a class="brand footer-brand" href="#home" aria-label="SCMS home">
          <span class="brand-mark" aria-hidden="true">
            <svg viewBox="0 0 52 48" fill="none"><path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/><path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/><path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/><circle cx="5" cy="30" r="2.5" fill="currentColor"/></svg>
          </span>
          <span class="brand-copy"><strong>SCMS</strong><small>School Staff &amp; Student ID Card System</small></span>
        </a>
        <p>Smart identification for a safer<br> and better learning environment.</p>
        <div class="social-links" aria-label="Social media">
          <a href="#contact" aria-label="Facebook"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M12 18v-7h2.4l.4-2.8H12V6.4c0-.8.2-1.3 1.4-1.3H15V2.6c-.3 0-1.2-.1-2.3-.1-2.3 0-3.8 1.4-3.8 3.9v1.8H6.5V11h2.4v7H12Z" fill="currentColor"/></svg></a>
          <a href="#contact" aria-label="Twitter"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M17.5 5.5a6 6 0 0 1-1.7.5 3 3 0 0 0 1.3-1.7 6 6 0 0 1-1.9.7 3 3 0 0 0-5.2 2c0 .2 0 .5.1.7a8.5 8.5 0 0 1-6.2-3.1 3 3 0 0 0 .9 4 3 3 0 0 1-1.4-.4v.1a3 3 0 0 0 2.4 2.9 3 3 0 0 1-1.4.1 3 3 0 0 0 2.8 2.1 6 6 0 0 1-3.7 1.3H2.4a8.5 8.5 0 0 0 4.6 1.4c5.5 0 8.5-4.6 8.5-8.5v-.4a6 6 0 0 0 1.5-1.7Z" fill="currentColor"/></svg></a>
          <a href="#contact" aria-label="LinkedIn"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4.3 7.3H1.5V18h2.8V7.3ZM2.9 2A1.7 1.7 0 1 0 3 5.4 1.7 1.7 0 0 0 2.9 2ZM18.5 11.9c0-3.2-1.7-4.7-4-4.7a3.5 3.5 0 0 0-3.1 1.7V7.3H8.6V18h2.8v-5.3c0-1.4.3-2.7 2-2.7s1.8 1.5 1.8 2.8V18H18v-6.1h.5Z" fill="currentColor"/></svg></a>
          <a href="#contact" aria-label="YouTube"><svg viewBox="0 0 20 20" aria-hidden="true"><path d="M18 6.2a2 2 0 0 0-1.4-1.4C15.4 4.5 10 4.5 10 4.5s-5.4 0-6.6.3A2 2 0 0 0 2 6.2C1.7 7.4 1.7 10 1.7 10s0 2.6.3 3.8a2 2 0 0 0 1.4 1.4c1.2.3 6.6.3 6.6.3s5.4 0 6.6-.3a2 2 0 0 0 1.4-1.4c.3-1.2.3-3.8.3-3.8s0-2.6-.3-3.8ZM8.3 12.7V7.3l4.6 2.7-4.6 2.7Z" fill="currentColor"/></svg></a>
        </div>
      </div>
      <nav class="footer-column" aria-label="Quick links">
        <h2>Quick Links</h2>
        <a href="#home">Home</a><a href="#about">About Us</a><a href="#features">Features</a><a href="#how-it-works">How It Works</a><a href="#contact">Contact</a>
      </nav>
      <nav class="footer-column" aria-label="Support">
        <h2>Support</h2>
        <a href="#contact">Help Center</a><a href="#contact">FAQs</a><a href="#contact">Privacy Policy</a><a href="#contact">Terms of Service</a>
      </nav>
      <address class="footer-column footer-contact">
        <h2>Contact Us</h2>
        <p><span aria-hidden="true">⌖</span> Greenwood High School<br><i></i> 123 Education Road, Kigali, Rwanda</p>
        <a href="tel:+250788123456"><span aria-hidden="true">⌕</span> +250 789 088 193</a>
        <a href="mailto:alphatechdesign1@gmail.com"><span aria-hidden="true">✉</span> alphatechdesign1@gmail.com</a>
      </address>
    </div>
    <div class="footer-bottom">
      <div class="container"><span>© <span id="current-year">2026</span> SCMS. All rights reserved.</span><span>Powered by School ID Management System</span></div>
    </div>
  </footer>
</body>
</html>
