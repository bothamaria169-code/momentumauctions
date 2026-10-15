<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
    exit;
}

$fullName = $_POST['fullName'] ?? '';
$email = $_POST['email'] ?? '';
$phone = $_POST['phone'] ?? '';
$position = $_POST['position'] ?? '';
$experience = $_POST['experience'] ?? '';
$message = $_POST['message'] ?? '';

if (empty($fullName) || empty($email) || empty($phone) || empty($position) || empty($experience) || empty($message)) {
    echo json_encode(['success' => false, 'message' => 'Please fill in all required fields.']);
    exit;
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Invalid email format.']);
    exit;
}

$mail = new PHPMailer(true);

try {
    //Server settings
    $mail->isSMTP();
    $mail->Host       = MAIL_HOST;
    $mail->SMTPAuth   = true;
    $mail->Username   = MAIL_USERNAME;
    $mail->Password   = MAIL_PASSWORD;
    $mail->SMTPSecure = MAIL_ENCRYPTION;
    $mail->Port       = MAIL_PORT;

    //Recipients
    $mail->setFrom($email, $fullName);
    $mail->addAddress(MAIL_USERNAME, 'Momentum Auctions Careers'); // Send to HR
    $mail->addReplyTo($email, $fullName);

    // Attachments
    if (isset($_FILES['cv']) && $_FILES['cv']['error'] == UPLOAD_ERR_OK) {
        $mail->addAttachment($_FILES['cv']['tmp_name'], $_FILES['cv']['name']);
    }

    // Content
    $mail->isHTML(true);
    $mail->Subject = 'New Career Application: ' . $position;
    $mail->Body    = "
        <h1>New Career Application</h1>
        <p><strong>Name:</strong> {$fullName}</p>
        <p><strong>Email:</strong> {$email}</p>
        <p><strong>Phone:</strong> {$phone}</p>
        <p><strong>Position:</strong> {$position}</p>
        <p><strong>Experience:</strong> {$experience}</p>
        <p><strong>Message:</strong><br>" . nl2br($message) . "</p>
    ";
    $mail->AltBody = "
        New Career Application\n
        Name: {$fullName}\n
        Email: {$email}\n
        Phone: {$phone}\n
        Position: {$position}\n
        Experience: {$experience}\n
        Message:\n{$message}
    ";

    $mail->send();
    echo json_encode(['success' => true, 'message' => 'Thank you for your application! We will review your information and get back to you soon.']);
} catch (Exception $e) {
    error_log('PHPMailer Error: ' . $mail->ErrorInfo);
    echo json_encode(['success' => false, 'message' => 'Message could not be sent. Please try again later.']);
}
?>
