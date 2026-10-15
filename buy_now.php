<?php
session_start();
require_once __DIR__ . '/seo.php';
require 'config.php';

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

$auction_id = $_GET['id'] ?? null;
if(!$auction_id) {
    header('Location: auctions.php');
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM auctions WHERE id=?");
$stmt->execute([$auction_id]);
$auction = $stmt->fetch();

if(!$auction) {
    die("Auction not found");
}

// Check if auction allows buy now
$allow_buy_now = $auction['allow_buy_now'] ?? 1;

$stmt = $pdo->prepare("SELECT MAX(bid_amount) as highest_bid FROM bids WHERE auction_id=?");
$stmt->execute([$auction_id]);
$highestBid = $stmt->fetch();
$currentPrice = $highestBid['highest_bid'] ?? $auction['start_price'];

// Use buy now price if set, otherwise use current bid
$buyNowPrice = $auction['buy_now_price'] ?? $currentPrice;
?>
<!DOCTYPE html>
<html>
<head>
<?php seo_head([
    'title'   => 'Buy Now',
    'noindex' => true,
]); ?>

    <link rel="stylesheet" href="assets/css/main.css">
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🚗 Purchase Request</h1>
            <p>Complete your vehicle purchase in just a few steps</p>
        </div>

        <div class="vehicle-preview">
            <div>
                <?php if(!empty($auction['image_url'])): ?>
                    <img src="<?= htmlspecialchars($auction['image_url']) ?>" alt="<?= htmlspecialchars($auction['item_name']) ?>" class="vehicle-image">
                <?php else: ?>
                    <img src="https://images.unsplash.com/photo-1621007947382-bb3c3994e3fb?w=800&h=600&fit=crop" alt="Vehicle" class="vehicle-image">
                <?php endif; ?>
            </div>
            
            <div class="vehicle-details">
                <h2><?= htmlspecialchars($auction['item_name']) ?></h2>
                
                <?php if($auction['year']): ?>
                <div class="detail-row">
                    <span class="detail-label">Year:</span>
                    <span class="detail-value"><?= $auction['year'] ?></span>
                </div>
                <?php endif; ?>
                
                <?php if($auction['mileage']): ?>
                <div class="detail-row">
                    <span class="detail-label">Mileage:</span>
                    <span class="detail-value"><?= number_format($auction['mileage']) ?> km</span>
                </div>
                <?php endif; ?>
                
                <?php if($auction['transmission']): ?>
                <div class="detail-row">
                    <span class="detail-label">Transmission:</span>
                    <span class="detail-value"><?= ucfirst($auction['transmission']) ?></span>
                </div>
                <?php endif; ?>
                
                <div class="price-highlight">
                    <div class="label">Buy Now Price</div>
                    <div class="amount">R<?= number_format($buyNowPrice, 2) ?></div>
                </div>
            </div>
        </div>

        <div class="form-container">
            <div id="alertBox" class="alert"></div>

            <div class="info-box">
                <div class="icon">📋</div>
                <p><strong>Important:</strong> Please complete all required fields accurately. Our team will review your purchase request and contact you within 24 hours to finalize the transaction and arrange vehicle inspection.</p>
            </div>

            <form id="purchaseForm" enctype="multipart/form-data">
                <input type="hidden" name="auction_id" value="<?= $auction_id ?>">
                <input type="hidden" name="amount" value="<?= $buyNowPrice ?>">
                <input type="hidden" name="vehicle_name" value="<?= htmlspecialchars($auction['item_name']) ?>">

                <!-- Personal Information -->
                <div class="form-section">
                    <h3>👤 Personal Information</h3>
                    
                    <div class="form-row">
                        <div class="form-group">
                            <label>Full Name <span class="required">*</span></label>
                            <input type="text" name="full_name" value="<?= htmlspecialchars($_SESSION['user_name']) ?>" required>
                        </div>

                        <div class="form-group">
                            <label>Email Address <span class="required">*</span></label>
                            <input type="email" name="email" value="<?= htmlspecialchars($_SESSION['user_email'] ?? '') ?>" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Phone Number <span class="required">*</span></label>
                            <input type="tel" name="phone" placeholder="+27 XX XXX XXXX" required>
                        </div>

                        <div class="form-group">
                            <label>ID/Passport Number <span class="required">*</span></label>
                            <input type="text" name="id_number" placeholder="Enter your ID number" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Physical Address <span class="required">*</span></label>
                        <textarea name="address" placeholder="Enter your full physical address" required></textarea>
                    </div>
                </div>

                <!-- Payment Information -->
                <div class="form-section">
                    <h3>💳 Payment Method</h3>
                    
                    <div class="payment-options">
                        <div class="payment-option" onclick="selectPayment('cash')">
                            <div class="icon">💵</div>
                            <strong>Cash</strong>
                        </div>
                        <div class="payment-option" onclick="selectPayment('bank_transfer')">
                            <div class="icon">🏦</div>
                            <strong>Bank Transfer</strong>
                        </div>
                        <div class="payment-option" onclick="selectPayment('finance')">
                            <div class="icon">💳</div>
                            <strong>Vehicle Finance</strong>
                        </div>
                        <div class="payment-option" onclick="selectPayment('other')">
                            <div class="icon">📋</div>
                            <strong>Other</strong>
                        </div>
                    </div>
                    <input type="hidden" name="payment_method" id="paymentMethod" required>

                    <div class="form-group" style="margin-top: 25px;">
                        <label>Payment Details</label>
                        <textarea name="payment_details" placeholder="Optional: Enter bank details, finance institution name, or any additional payment information"></textarea>
                    </div>
                </div>

                <!-- Proof of Payment -->
                <div class="form-section">
                    <h3>📎 Proof of Payment/Deposit (Optional)</h3>
                    
                    <div class="form-group">
                        <div class="file-upload-area" onclick="document.getElementById('proofUpload').click()">
                            <div class="icon">📁</div>
                            <p>Click to upload proof of payment or deposit slip</p>
                            <small>Accepted formats: PDF, JPG, PNG (Maximum 5MB)</small>
                            <input type="file" id="proofUpload" name="proof_of_payment" accept=".pdf,.jpg,.jpeg,.png">
                            <div class="file-name" id="fileName"></div>
                        </div>
                    </div>
                </div>

                <!-- Additional Notes -->
                <div class="form-section">
                    <h3>📝 Additional Information</h3>
                    
                    <div class="form-group">
                        <label>Special Requests or Questions</label>
                        <textarea name="notes" placeholder="Optional: Any additional information, special requests, or questions you'd like to share with us..."></textarea>
                    </div>
                </div>

                <!-- Submit Buttons -->
                <div class="btn-group">
                    <button type="button" class="btn btn-secondary" onclick="window.location.href='auction.php?id=<?= $auction_id ?>'">
                        ← Cancel
                    </button>
                    <button type="submit" class="btn btn-primary" id="submitBtn">
                        Submit Purchase Request →
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        let selectedPayment = '';

        function selectPayment(method) {
            selectedPayment = method;
            document.getElementById('paymentMethod').value = method;
            
            document.querySelectorAll('.payment-option').forEach(opt => {
                opt.classList.remove('selected');
            });
            event.currentTarget.classList.add('selected');
        }

        document.getElementById('proofUpload').addEventListener('change', function(e) {
            const fileName = e.target.files[0]?.name || '';
            const fileNameDiv = document.getElementById('fileName');
            if(fileName) {
                fileNameDiv.textContent = '✓ ' + fileName;
                fileNameDiv.classList.add('show');
            } else {
                fileNameDiv.classList.remove('show');
            }
        });

        document.getElementById('purchaseForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            
            if(!selectedPayment) {
                showAlert('error', '⚠️ Please select a payment method');
                return;
            }
            
            const formData = new FormData(this);
            const submitBtn = document.getElementById('submitBtn');
            submitBtn.disabled = true;
            submitBtn.textContent = 'Processing...';
            
            try {
                const response = await fetch('process_purchase.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if(result.success) {
                    showAlert('success', '✅ Purchase request submitted successfully! We will contact you shortly.');
                    setTimeout(() => {
                        window.location.href = 'user_dashboard.php';
                    }, 2000);
                } else {
                    showAlert('error', '❌ ' + (result.message || 'An error occurred. Please try again.'));
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Submit Purchase Request →';
                }
            } catch(error) {
                showAlert('error', '❌ An error occurred. Please try again.');
                submitBtn.disabled = false;
                submitBtn.textContent = 'Submit Purchase Request →';
            }
        });

        function showAlert(type, message) {
            const alertBox = document.getElementById('alertBox');
            alertBox.className = 'alert alert-' + type + ' show';
            alertBox.textContent = message;
            window.scrollTo({ top: 0, behavior: 'smooth' });
            setTimeout(() => alertBox.classList.remove('show'), 6000);
        }
    </script>
</body>
</html>