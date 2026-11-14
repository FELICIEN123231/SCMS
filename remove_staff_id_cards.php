<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

echo "=== SCMS Staff ID Card Removal Script ===\n\n";

// Confirmation guard
if (!isset($_SERVER['argv'][1]) || $_SERVER['argv'][1] !== '--confirm') {
    echo "ERROR: This script requires --confirm flag to execute.\n";
    echo "Usage: php remove_staff_id_cards.php --confirm\n";
    exit(1);
}

try {
    $pdo = scms_database();
    echo "Database connected successfully.\n";

    // Step 1: Audit counts BEFORE deletion
    echo "\n--- PRE-DELETION AUDIT (Staff card_type only) ---\n";

    $countTemplates = $pdo->query("SELECT COUNT(*) FROM card_templates WHERE card_type = 'staff'")->fetchColumn();
    $countCards = $pdo->query("SELECT COUNT(*) FROM id_cards WHERE card_type = 'staff'")->fetchColumn();
    $countBatches = $pdo->query("SELECT COUNT(*) FROM card_generation_batches WHERE card_type = 'staff'")->fetchColumn();
    $countSequences = $pdo->query("SELECT COUNT(*) FROM card_number_sequences WHERE card_type = 'staff'")->fetchColumn();

    echo "card_templates (staff):          $countTemplates\n";
    echo "id_cards (staff):                $countCards\n";
    echo "card_generation_batches (staff): $countBatches\n";
    echo "card_number_sequences (staff):   $countSequences\n";

    // Sanity check: confirm student records exist and will NOT be touched
    $studentTemplates = $pdo->query("SELECT COUNT(*) FROM card_templates WHERE card_type = 'student'")->fetchColumn();
    $studentCards = $pdo->query("SELECT COUNT(*) FROM id_cards WHERE card_type = 'student'")->fetchColumn();
    echo "\n--- SANITY CHECK (Student records to PRESERVE) ---\n";
    echo "card_templates (student): $studentTemplates\n";
    echo "id_cards (student):       $studentCards\n";

    // Step 2: Begin transaction
    $pdo->beginTransaction();
    echo "\nTransaction started.\n";

    try {
        // Delete in dependency-safe order:
        // 1. id_cards (references card_templates.template_id -> ON DELETE SET NULL)
        // 2. card_generation_batches (references card_templates.template_id -> ON DELETE SET NULL)
        // 3. card_templates (staff only)
        // 4. card_number_sequences (staff only)

        // Delete staff id_cards
        $stmt = $pdo->prepare("DELETE FROM id_cards WHERE card_type = 'staff'");
        $stmt->execute();
        $deletedCards = $stmt->rowCount();
        echo "Deleted $deletedCards rows from id_cards (staff).\n";

        // Delete staff card generation batches
        $stmt = $pdo->prepare("DELETE FROM card_generation_batches WHERE card_type = 'staff'");
        $stmt->execute();
        $deletedBatches = $stmt->rowCount();
        echo "Deleted $deletedBatches rows from card_generation_batches (staff).\n";

        // Delete staff card templates
        $stmt = $pdo->prepare("DELETE FROM card_templates WHERE card_type = 'staff'");
        $stmt->execute();
        $deletedTemplates = $stmt->rowCount();
        echo "Deleted $deletedTemplates rows from card_templates (staff).\n";

        // Delete staff card number sequences
        $stmt = $pdo->prepare("DELETE FROM card_number_sequences WHERE card_type = 'staff'");
        $stmt->execute();
        $deletedSequences = $stmt->rowCount();
        echo "Deleted $deletedSequences rows from card_number_sequences (staff).\n";

        // Commit transaction
        $pdo->commit();
        echo "\nTransaction committed successfully.\n";

    } catch (Throwable $e) {
        $pdo->rollBack();
        echo "\nERROR: Transaction rolled back due to: " . $e->getMessage() . "\n";
        exit(1);
    }

    // Step 3: Post-deletion verification
    echo "\n--- POST-DELETION VERIFICATION ---\n";
    $remainingStaffTemplates = $pdo->query("SELECT COUNT(*) FROM card_templates WHERE card_type = 'staff'")->fetchColumn();
    $remainingStaffCards = $pdo->query("SELECT COUNT(*) FROM id_cards WHERE card_type = 'staff'")->fetchColumn();
    $remainingStudentTemplates = $pdo->query("SELECT COUNT(*) FROM card_templates WHERE card_type = 'student'")->fetchColumn();
    $remainingStudentCards = $pdo->query("SELECT COUNT(*) FROM id_cards WHERE card_type = 'student'")->fetchColumn();

    echo "Remaining card_templates (staff):   $remainingStaffTemplates (should be 0)\n";
    echo "Remaining id_cards (staff):         $remainingStaffCards (should be 0)\n";
    echo "Remaining card_templates (student): $remainingStudentTemplates (should be > 0)\n";
    echo "Remaining id_cards (student):       $remainingStudentCards (should be > 0)\n";

    if ($remainingStaffTemplates > 0 || $remainingStaffCards > 0) {
        echo "\nWARNING: Some staff records remain. Manual cleanup may be needed.\n";
        exit(1);
    }

    if ($remainingStudentTemplates === 0 || $remainingStudentCards === 0) {
        echo "\nCRITICAL WARNING: Student records appear to be missing! Investigate immediately.\n";
        exit(1);
    }

    echo "\n=== Database cleanup complete. Student ID Card data is intact. ===\n";

} catch (Throwable $e) {
    echo "FATAL ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
