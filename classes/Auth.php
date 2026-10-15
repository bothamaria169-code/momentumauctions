<?php
use PHPMailer\PHPMailer\PHPMailer;

class Auth {
    private $db;

    public function __construct() {
        $this->db = Database::connect();
    }

    public function register($name, $email, $pass, $phone) {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) return ['success' => false, 'message' => 'Email exists'];

        $hash = password_hash($pass, PASSWORD_DEFAULT);
        $otp = rand(100000, 999999);
        
        $stmt = $this->db->prepare("INSERT INTO users (full_name, email, password, phone, otp_code, otp_expiry) VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))");
        if ($stmt->execute([$name, $email, $hash, $phone, $otp])) {
            $this->sendOTP($email, $otp);
            $_SESSION['verify_email'] = $email;
            return ['success' => true, 'redirect' => 'verify.php'];
        }
        return ['success' => false, 'message' => 'Registration failed'];
    }

    public function login($email, $pass) {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($pass, $user['password'])) {
            $otp = rand(100000, 999999);
            $this->db->prepare("UPDATE users SET otp_code = ?, otp_expiry = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE id = ?")->execute([$otp, $user['id']]);
            $this->sendOTP($email, $otp);
            $_SESSION['verify_email'] = $email;
            return ['success' => true, 'redirect' => 'verify.php'];
        }
        return ['success' => false, 'message' => 'Invalid credentials'];
    }

    public function verify($email, $code) {
        $stmt = $this->db->prepare("SELECT * FROM users WHERE email = ? AND otp_code = ? AND otp_expiry > NOW()");
        $stmt->execute([$email, $code]);
        $user = $stmt->fetch();

        if ($user) {
            $this->db->prepare("UPDATE users SET is_verified = 1, otp_code = NULL WHERE id = ?")->execute([$user['id']]);
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_role'] = $user['role'];
            return ['success' => true, 'role' => $user['role']];
        }
        return ['success' => false, 'message' => 'Invalid or expired OTP'];
    }

    private function sendOTP($email, $otp) {
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host = SMTP_HOST;
            $mail->SMTPAuth = true;
            $mail->Username = SMTP_USER;
            $mail->Password = SMTP_PASS;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = 587;
            $mail->setFrom(SMTP_USER, 'Momentum Auctions');
            $mail->addAddress($email);
            $mail->Subject = 'Your Verification Code';
            $mail->Body = "Your OTP is: $otp";
            $mail->send();
        } catch (Exception $e) {}
    }
}
?>