<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
header('Content-Type: application/json');
$currentUser = scms_require_auth();
if (!scms_has_permission('cards.generate')) { http_response_code(403); echo json_encode(['error'=>'Forbidden']); exit; }

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$school = $input['school'] ?? 'School';
$type = $input['type'] ?? 'staff';
$primary = $input['primary'] ?? '#2563eb';

$layout = '<div class="scms-card-print scms-card-' . ($type==='staff'?'staff':'student') . '">'
  . '<div class="scms-card-band" style="background:linear-gradient(90deg,' . $primary . ',#1d4ed8);"></div>'
  . '<div class="scms-card-body"><div class="scms-card-school">{{SCHOOL_NAME}}</div>'
  . '<div class="scms-card-type">' . ucfirst($type) . ' Identification Card</div>'
  . '<div class="scms-card-photo-wrap"><img class="scms-card-photo" src="{{PHOTO_URL}}" alt=""></div>'
  . '<div class="scms-card-details">'
  . '<div class="scms-card-field"><span class="scms-card-label">Name</span><span class="scms-card-value">{{PERSON_NAME}}</span></div>'
  . '<div class="scms-card-field"><span class="scms-card-label">ID</span><span class="scms-card-value">{{PERSON_CODE}}</span></div>'
  . '</div></div>'
  . '<div class="scms-card-foot"><div class="scms-card-number">{{CARD_NUMBER}}</div>'
  . '<div class="scms-card-qr" id="scms-card-qr"></div>'
  . '<div class="scms-card-valid">Valid until {{EXPIRY_DATE}}</div></div></div>';

$prompt = 'Generate a CR80 ID card design (85.60x53.98mm), professional, full-color, rounded corners, '
  . 'layout: school name header, photo placeholder, name/ID/department fields, QR code footer. '
  . 'Style: modern corporate, high contrast text, clear photograph area. '
  . 'Theme: ' . $type . ' identification card for ' . $school . ', primary color ' . $primary . '.';
echo json_encode(['layout'=>$layout,'tokens'=>['primary'=>$primary],'metadata'=>['ai_prompt'=>$prompt]]);
