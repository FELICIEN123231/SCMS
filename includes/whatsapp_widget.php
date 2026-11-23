<?php
declare(strict_types=1);

/**
 * SCMS Reusable WhatsApp Floating Contact Widget Component
 * 
 * Configurable parameters before inclusion:
 * - $waPhone: string (e.g. '250724856895')
 * - $waAgentName: string (e.g. 'SCMS Advisory Team')
 * - $waResponseTime: string (e.g. 'Replies in < 5 mins')
 * - $waPromptText: string (Preview message bubble)
 * - $waPrefillMessage: string (Text passed into WhatsApp draft)
 * - $waAutoDelay: int (Milliseconds before prompt shows, 0 to disable)
 */

$waPhone = $waPhone ?? '250724856895';
$waAgentName = $waAgentName ?? 'SCMS Support  Felicien';
$waResponseTime = $waResponseTime ?? 'Typically replies in < 5 mins';
$waPromptText = $waPromptText ?? "Hello! 👋 Have questions regarding student or staff ID cards, batch printing, or verification? Let's chat!";
$waPrefillMessage = $waPrefillMessage ?? "Hello SCMS team! I have a question regarding the school ID card management system.";
$waAutoDelay = isset($waAutoDelay) ? (int)$waAutoDelay : 6000;
?>

<!-- WhatsApp Contact Widget Component -->
<div 
  class="scms-wa-container" 
  id="scmsWaWidget"
  data-phone="<?= htmlspecialchars($waPhone, ENT_QUOTES, 'UTF-8') ?>"
  data-message="<?= htmlspecialchars($waPrefillMessage, ENT_QUOTES, 'UTF-8') ?>"
  data-auto-delay="<?= $waAutoDelay ?>"
  aria-live="polite"
>
  <!-- Expandable Chat Preview Card -->
  <div class="scms-wa-card" id="scmsWaCard" role="dialog" aria-hidden="true" aria-labelledby="scmsWaAgentTitle">
    <div class="scms-wa-header">
      <div class="scms-wa-avatar-wrap">
        <div class="scms-wa-avatar">SC</div>
        <span class="scms-wa-status-dot" aria-label="Online status"></span>
      </div>
      <div class="scms-wa-header-meta">
        <strong id="scmsWaAgentTitle"><?= htmlspecialchars($waAgentName, ENT_QUOTES, 'UTF-8') ?></strong>
        <small><?= htmlspecialchars($waResponseTime, ENT_QUOTES, 'UTF-8') ?></small>
      </div>
      <button type="button" class="scms-wa-close-btn" aria-label="Close conversation preview">&times;</button>
    </div>

    <div class="scms-wa-body">
      <div class="scms-wa-bubble">
        <p><?= htmlspecialchars($waPromptText, ENT_QUOTES, 'UTF-8') ?></p>
        <span class="scms-wa-time">Just now</span>
      </div>
    </div>

    <div class="scms-wa-footer">
      <a 
        href="#" 
        class="scms-wa-cta-link" 
        target="_blank" 
        rel="noopener noreferrer"
        aria-label="Start WhatsApp conversation in new window"
      >
        <svg viewBox="0 0 24 24">
          <path d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01A9.816 9.816 0 0 0 12.04 2zm0 18.15c-1.49 0-2.94-.4-4.21-1.15l-.3-.18-3.12.82.83-3.04-.2-.31a8.16 8.16 0 0 1-1.26-4.38c0-4.54 3.7-8.24 8.25-8.24 2.2 0 4.27.86 5.82 2.42a8.18 8.18 0 0 1 2.41 5.83c.02 4.54-3.68 8.23-8.22 8.23zm4.52-6.17c-.25-.12-1.47-.72-1.69-.81-.23-.08-.39-.12-.56.12-.17.25-.64.81-.79.97-.14.17-.29.19-.54.06-.25-.12-1.05-.39-1.99-1.23-.74-.66-1.23-1.47-1.38-1.72-.14-.25-.02-.38.11-.51.11-.11.25-.29.37-.43.12-.14.17-.25.25-.41.08-.17.04-.31-.02-.43s-.56-1.34-.76-1.84c-.2-.48-.41-.42-.56-.43h-.48c-.17 0-.43.06-.66.31-.22.25-.86.84-.86 2.05 0 1.21.88 2.38 1 2.54.12.17 1.74 2.66 4.22 3.73.59.25 1.05.41 1.41.52.59.19 1.13.16 1.56.1.48-.07 1.47-.6 1.67-1.18.21-.58.21-1.07.14-1.18-.06-.1-.23-.17-.48-.29z"/>
        </svg>
        <span>Open WhatsApp Chat</span>
      </a>
      <div class="scms-wa-privacy-note">Official WhatsApp Business Line &bull; Secure Connection</div>
    </div>
  </div>

  <!-- Primary Floating Action Button (FAB) -->
  <button type="button" class="scms-wa-fab" aria-label="Open WhatsApp live inquiry">
    <span class="scms-wa-badge" aria-hidden="true">1</span>
    <svg viewBox="0 0 24 24" class="scms-wa-fab-icon">
      <path d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01A9.816 9.816 0 0 0 12.04 2zm0 18.15c-1.49 0-2.94-.4-4.21-1.15l-.3-.18-3.12.82.83-3.04-.2-.31a8.16 8.16 0 0 1-1.26-4.38c0-4.54 3.7-8.24 8.25-8.24 2.2 0 4.27.86 5.82 2.42a8.18 8.18 0 0 1 2.41 5.83c.02 4.54-3.68 8.23-8.22 8.23zm4.52-6.17c-.25-.12-1.47-.72-1.69-.81-.23-.08-.39-.12-.56.12-.17.25-.64.81-.79.97-.14.17-.29.19-.54.06-.25-.12-1.05-.39-1.99-1.23-.74-.66-1.23-1.47-1.38-1.72-.14-.25-.02-.38.11-.51.11-.11.25-.29.37-.43.12-.14.17-.25.25-.41.08-.17.04-.31-.02-.43s-.56-1.34-.76-1.84c-.2-.48-.41-.42-.56-.43h-.48c-.17 0-.43.06-.66.31-.22.25-.86.84-.86 2.05 0 1.21.88 2.38 1 2.54.12.17 1.74 2.66 4.22 3.73.59.25 1.05.41 1.41.52.59.19 1.13.16 1.56.1.48-.07 1.47-.6 1.67-1.18.21-.58.21-1.07.14-1.18-.06-.1-.23-.17-.48-.29z"/>
    </svg>
  </button>
</div>
