<?php
session_start();
require 'config.php';
require 'vendor/autoload.php'; // Make sure PHPMailer is installed via Composer

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

header('Content-Type: application/json');

if(!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please login to continue']);
    exit();
}

if($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

try {
    $auction_id = $_POST['auction_id'] ?? null;
    $full_name = $_POST['full_name'] ?? '';
    $email = $_POST['email'] ?? '';
    $phone = $_POST['phone'] ?? '';
    $id_number = $_POST['id_number'] ?? '';
    $payment_method = $_POST['payment_method'] ?? '';
    $payment_details = $_POST['payment_details'] ?? '';
    $notes = $_POST['notes'] ?? '';
    $amount = $_POST['amount'] ?? 0;

    // Validate required fields
    if(!$auction_id || !$full_name || !$email || !$phone || !$id_number || !$payment_method) {
        echo json_encode(['success' => false, 'message' => 'Please fill in all required fields']);
        exit();
    }

    // Get auction details
    $stmt = $pdo->prepare("SELECT * FROM auctions WHERE id = ?");
    $stmt->execute([$auction_id]);
    $auction = $stmt->fetch();

    if(!$auction) {
        echo json_encode(['success' => false, 'message' => 'Auction not found']);
        exit();
    }

    // Handle file upload
    $proof_filename = null;
    if(isset($_FILES['proof_of_payment']) && $_FILES['proof_of_payment']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = 'uploads/proofs/';
        if(!file_exists($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }

        $file_extension = pathinfo($_FILES['proof_of_payment']['name'], PATHINFO_EXTENSION);
        $allowed_extensions = ['pdf', 'jpg', 'jpeg', 'png'];

        if(in_array(strtolower($file_extension), $allowed_extensions)) {
            if($_FILES['proof_of_payment']['size'] <= 5242880) { // 5MB
                $proof_filename = 'proof_' . time() . '_' . uniqid() . '.' . $file_extension;
                move_uploaded_file($_FILES['proof_of_payment']['tmp_name'], $upload_dir . $proof_filename);
            }
        }
    }

    // Insert into database
    $stmt = $pdo->prepare("
        INSERT INTO purchase_requests 
        (auction_id, full_name, email, phone, id_number, payment_details, notes, amount, proof_of_payment, status) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
    ");
    
    $stmt->execute([
        $auction_id,
        $full_name,
        $email,
        $phone,
        $id_number,
        $payment_method . ($payment_details ? ': ' . $payment_details : ''),
        $notes,
        $amount,
        $proof_filename
    ]);

    $request_id = $pdo->lastInsertId();

    // Send email notification using PHPMailer
    $mail = new PHPMailer(true);

    try {
        // Server settings — use the shared, verified SMTP config so this
        // stays in step with the rest of the site (was pointing at a Gmail
        // host with a momentumcreations.co.za mailbox that cannot authenticate).
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = MAIL_ENCRYPTION;
        $mail->Port       = MAIL_PORT;
        $mail->CharSet    = 'UTF-8';
        $mail->SMTPOptions = [
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
        ];

        // Recipients — the From address must match the authenticated mailbox
        $mail->setFrom(MAIL_FROM_EMAIL, MAIL_FROM_NAME);
        $mail->addAddress(MAIL_FROM_EMAIL, 'Momentum Auctions Admin');
        $mail->addReplyTo($email, $full_name);

        // Content
        $mail->isHTML(true);
        $mail->Subject = 'New Purchase Request - ' . $auction['item_name'];
        
        $mail->Body = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: linear-gradient(135deg, #c8102e 0%, #a00d25 100%); color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; margin: 20px 0; }
                .info-row { margin: 10px 0; padding: 10px; background: white; border-left: 3px solid #c8102e; }
                .label { font-weight: bold; color: #c8102e; }
                .footer { text-align: center; color: #666; font-size: 12px; margin-top: 20px; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>🚗 New Purchase Request</h2>
                </div>
                <div class='content'>
                    <h3>Vehicle Details</h3>
                    <div class='info-row'>
                        <span class='label'>Vehicle:</span> {$auction['item_name']}
                    </div>
                    <div class='info-row'>
                        <span class='label'>Purchase Amount:</span> R" . number_format($amount, 2) . "
                    </div>
                    
                    <h3 style='margin-top: 20px;'>Customer Information</h3>
                    <div class='info-row'>
                        <span class='label'>Full Name:</span> {$full_name}
                    </div>
                    <div class='info-row'>
                        <span class='label'>Email:</span> {$email}
                    </div>
                    <div class='info-row'>
                        <span class='label'>Phone:</span> {$phone}
                    </div>
                    <div class='info-row'>
                        <span class='label'>ID Number:</span> {$id_number}
                    </div>
                    
                    <h3 style='margin-top: 20px;'>Payment Information</h3>
                    <div class='info-row'>
                        <span class='label'>Payment Method:</span> {$payment_method}
                    </div>
                    " . ($payment_details ? "<div class='info-row'><span class='label'>Payment Details:</span> {$payment_details}</div>" : "") . "
                    " . ($notes ? "<div class='info-row'><span class='label'>Additional Notes:</span> {$notes}</div>" : "") . "
                    " . ($proof_filename ? "<div class='info-row'><span class='label'>Proof of Payment:</span> Attached</div>" : "") . "
                    
                    <p style='margin-top: 20px; padding: 15px; background: #fff3cd; border: 1px solid #ffc107; border-radius: 5px;'>
                        <strong>⚠️ Action Required:</strong> Please review this purchase request and contact the customer within 24 hours.
                    </p>
                </div>
                <div class='footer'>
                    <p>Request ID: #{$request_id}</p>
                    <p>&copy; " . date('Y') . " Momentum Auctions. All rights reserved.</p>
                </div>
            </div>
        </body>
        </html>
        ";

        // Attach proof of payment if uploaded
        if($proof_filename) {
            $mail->addAttachment('uploads/proofs/' . $proof_filename);
        }

        $mail->send();

        // Send confirmation email to customer
        $customerMail = clone $mail;
        $customerMail->clearAddresses();
        $customerMail->addAddress($email, $full_name);
        $customerMail->Subject = 'Purchase Request Confirmation - ' . $auction['item_name'];
        
        $customerMail->Body = "
        <html>
        <head>
            <style>
                body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
                .container { max-width: 600px; margin: 0 auto; padding: 20px; }
                .header { background: linear-gradient(135deg, #c8102e 0%, #a00d25 100%); color: white; padding: 20px; text-align: center; }
                .content { background: #f9f9f9; padding: 20px; margin: 20px 0; }
                .info-row { margin: 10px 0; padding: 10px; background: white; border-left: 3px solid #c8102e; }
                .label { font-weight: bold; color: #c8102e; }
            </style>
        </head>
        <body>
            <div class='container'>
                <div class='header'>
                    <h2>✅ Purchase Request Received</h2>
                </div>
                <div class='content'>
                    <p>Dear {$full_name},</p>
                    <p>Thank you for your purchase request. We have received your information and will contact you within 24 hours to finalize the transaction.</p>
                    
                    <h3>Request Summary</h3>
                    <div class='info-row'>
                        <span class='label'>Vehicle:</span> {$auction['item_name']}
                    </div>
                    <div class='info-row'>
                        <span class='label'>Amount:</span> R" . number_format($amount, 2) . "
                    </div>
                    <div class='info-row'>
                        <span class='label'>Request ID:</span> #{$request_id}
                    </div>
                    
                    <p style='margin-top: 20px;'>If you have any questions, please don't hesitate to contact us:</p>
                    <p><strong>📞 Phone:</strong> +27 10 516 0683<br>
                    <strong>📧 Email:</strong> info@momentumauctions.co.za</p>
                </div>
            </div>
        </body>
        </html>
        ";

        $customerMail->send();

    } catch (Exception $e) {
        // Log email error but don't fail the request
        error_log("Email sending failed: {$mail->ErrorInfo}");
    }

    echo json_encode([
        'success' => true,
        'message' => 'Purchase request submitted successfully',
        'request_id' => $request_id
    ]);

} catch(Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'An error occurred: ' . $e->getMessage()
    ]);
}
?>