<?php
/**
 * Momentum Auctions Email Helper
 * Complete email system for auction notifications
 *
 * All sending goes through sendMail() in mailer.php (SMTP).
 */

require_once __DIR__ . '/mailer.php';

/**
 * Send Welcome Email to New Users
 * 
 * @param array $userData User information
 * @return bool Success status
 */
function sendWelcomeEmail($userData) {
    $userEmail = $userData['email'];
    $userName = $userData['name'];
    $regFee = function_exists('regFeeLabel') ? regFeeLabel() : 'the registration deposit';

    $emailTemplate = getWelcomeEmailTemplate();
    $emailBody = str_replace(
        ['[USER_NAME]', '[REG_FEE]'],
        [htmlspecialchars($userName), htmlspecialchars($regFee)],
        $emailTemplate
    );

    $subject = 'Welcome to Momentum Auctions';

    $mailSent = sendMail($userEmail, $subject, $emailBody, $userName);
    
    if ($mailSent) {
        error_log("Welcome email sent successfully to: $userEmail");
    } else {
        error_log("Failed to send welcome email to: $userEmail");
    }
    
    return $mailSent;
}

/**
 * Send Bid Confirmation Email
 * 
 * @param array $bidData Bid information
 * @return bool Success status
 */
function sendBidConfirmationEmail($bidData) {
    $userEmail = $bidData['email'];
    $userName = $bidData['name'];
    $vehicleName = $bidData['vehicle_name'];
    $bidAmount = number_format($bidData['bid_amount'], 2);
    $currentHighBid = number_format($bidData['current_high_bid'], 2);
    $bidCount = $bidData['bid_count'];
    $auctionEndTime = $bidData['auction_end_time'];
    $isWinning = $bidData['is_winning'];
    $auctionUrl = !empty($bidData['auction_id'])
        ? 'https://momentumauctions.co.za/auction.php?id=' . (int)$bidData['auction_id']
        : 'https://momentumauctions.co.za/user_dashboard.php';

    $emailTemplate = getBidConfirmationEmailTemplate();

    $emailBody = str_replace(
        [
            '[USER_NAME]',
            '[VEHICLE_NAME]',
            '[BID_AMOUNT]',
            '[CURRENT_HIGH_BID]',
            '[BID_COUNT]',
            '[AUCTION_END_TIME]',
            '[STATUS_TITLE]',
            '[STATUS_MESSAGE]',
            '[STATUS_COLOR]',
            '[STATUS_ICON]',
            '[INTRO_LINE]',
            '[CTA_URL]',
            '[CTA_LABEL]'
        ],
        [
            htmlspecialchars($userName),
            htmlspecialchars($vehicleName),
            $bidAmount,
            $currentHighBid,
            $bidCount,
            date('d M Y, H:i', strtotime($auctionEndTime)),
            $isWinning ? 'Bid Received' : 'You Have Been Outbid',
            $isWinning ? 'You are currently the highest bidder.' : 'Another bidder has placed a higher bid.',
            $isWinning ? '#28a745' : '#c8102e',
            $isWinning ? '&#10004;' : '&#9888;',
            $isWinning
                ? 'Thank you, your bid has been placed successfully. Here are the details:'
                : 'Your bid on this vehicle is no longer the highest. If you are still interested, place a higher bid before the auction closes.',
            $auctionUrl,
            $isWinning ? 'View Auction' : 'Place a Higher Bid'
        ],
        $emailTemplate
    );

    $subject = $isWinning
        ? 'Bid received: ' . $vehicleName
        : 'You have been outbid: ' . $vehicleName;

    $mailSent = sendMail($userEmail, $subject, $emailBody, $userName);
    
    if ($mailSent) {
        error_log("Bid confirmation email sent to: $userEmail for vehicle: $vehicleName");
    } else {
        error_log("Failed to send bid confirmation email to: $userEmail");
    }
    
    return $mailSent;
}

/**
 * Send Auction Win Email
 * 
 * @param array $winnerData Winner and vehicle information
 * @return bool Success status
 */
function sendAuctionWinEmail($winnerData) {
    $userEmail = $winnerData['email'];
    $userName = $winnerData['name'];
    $paymentRef = $winnerData['payment_ref'];
    $vehicleDescription = $winnerData['vehicle_description'];
    $vinNumber = $winnerData['vin_number'];
    $accessories = $winnerData['accessories'];
    $invoiceNumber = $winnerData['invoice_number'];
    $salesPrice = number_format($winnerData['sales_price'], 2);
    $buyersPremium = number_format($winnerData['buyers_premium'], 2);
    $docFee = number_format($winnerData['doc_fee'], 2);
    $vatAmount = number_format($winnerData['vat'], 2);
    $totalAmount = number_format($winnerData['total_amount'], 2);
    
    // Bank details (update with your actual bank details)
    $bankName = 'First National Bank (FNB)';
    $accountNumber = '62XXXXXXXXXX'; // Update this
    $branchCode = 'XXXXXX'; // Update this
    
    $emailTemplate = file_get_contents(__DIR__ . '/auction-win-email-template.html');
    
    $emailBody = str_replace(
        [
            '[USER_NAME]',
            '[VEHICLE_DESCRIPTION]',
            '[VIN_NUMBER]',
            '[ACCESSORIES]',
            '[INVOICE_NUMBER]',
            '[TOTAL_AMOUNT]',
            '[SALES_PRICE]',
            '[BUYERS_PREMIUM]',
            '[DOC_FEE]',
            '[VAT_AMOUNT]',
            '[PAYMENT_REF]',
            '[BANK_NAME]',
            '[ACCOUNT_NUMBER]',
            '[BRANCH_CODE]'
        ],
        [
            $userName,
            $vehicleDescription,
            $vinNumber,
            $accessories,
            $invoiceNumber,
            $totalAmount,
            $salesPrice,
            $buyersPremium,
            $docFee,
            $vatAmount,
            $paymentRef,
            $bankName,
            $accountNumber,
            $branchCode
        ],
        $emailTemplate
    );
    
    $headers = getEmailHeaders();
    $subject = '🏆 Congratulations! You Won - ' . $vehicleDescription;

    // Winner email covers payment + collection — replies go to finance@
    $mailSent = sendMail($userEmail, $subject, $emailBody, $userName, MAIL_REPLY_TO_FINANCE);
    
    if ($mailSent) {
        error_log("Auction win email sent successfully to: $userEmail (Invoice: $invoiceNumber)");
    } else {
        error_log("Failed to send auction win email to: $userEmail (Invoice: $invoiceNumber)");
    }
    
    return $mailSent;
}

/**
 * Send Custom Email from Dashboard
 * 
 * @param array $emailData Email information
 * @return bool Success status
 */
function sendCustomEmail($emailData) {
    $recipientEmail = $emailData['to'];
    $recipientName = $emailData['name'];
    $subject = $emailData['subject'];
    $message = $emailData['message'];
    
    $emailTemplate = getCustomEmailTemplate();
    
    $emailBody = str_replace(
        [
            '[USER_NAME]',
            '[MESSAGE_CONTENT]'
        ],
        [
            $recipientName,
            nl2br($message)
        ],
        $emailTemplate
    );
    
    $headers = getEmailHeaders();
    
    $mailSent = sendMail($recipientEmail, $subject, $emailBody);
    
    if ($mailSent) {
        error_log("Custom email sent to: $recipientEmail - Subject: $subject");
    } else {
        error_log("Failed to send custom email to: $recipientEmail");
    }
    
    return $mailSent;
}

/**
 * Get Standard Email Headers
 * 
 * @return array Email headers
 */
function getEmailHeaders() {
    return [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: Momentum Auctions <noreply@momentumauctions.co.za>',
        'Reply-To: info@momentumauctions.co.za',
        'X-Mailer: PHP/' . phpversion(),
    ];
}

/**
 * Welcome Email Template
 * 
 * @return string HTML email template
 */
function getWelcomeEmailTemplate() {
    return '
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Welcome to Momentum Auctions</title>
</head>
<body style="margin: 0; padding: 0; font-family: Arial, sans-serif; background-color: #f4f4f4;">
    <table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f4f4f4; padding: 20px 0;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0" border="0" style="background-color: #ffffff; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                    
                    <!-- Header with Logo -->
                    <tr>
                        <td style="background-color: #ffffff; padding: 30px 40px; text-align: center; border-bottom: 3px solid #c8102e;">
                            <img src="https://momentumauctions.co.za/logo.png" alt="Momentum Auctions" style="max-width: 350px; height: auto;">
                        </td>
                    </tr>
                    
                    <!-- Welcome Hero Section -->
                    <tr>
                        <td style="background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%); padding: 40px; text-align: center; color: #ffffff;">
                            <h1 style="margin: 0 0 10px 0; font-size: 32px; font-weight: bold;">
                                🎉 Welcome to Momentum Auctions!
                            </h1>
                            <p style="margin: 0; font-size: 18px; opacity: 0.9;">
                                Hi [USER_NAME], we\'re thrilled to have you on board!
                            </p>
                        </td>
                    </tr>
                    
                    <!-- Main Content -->
                    <tr>
                        <td style="padding: 40px;">
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 0 0 20px 0;">
                                Your account has been successfully created. You can browse every live auction right away.
                            </p>
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 0 0 20px 0;">
                                <strong>Ready to bid?</strong> Pay the refundable registration deposit of [REG_FEE] first. Request our banking details from your dashboard, then upload your proof of payment. We approve it within 1&ndash;2 business days and you can start bidding.
                            </p>
                            
                            <h2 style="color: #1a1a2e; font-size: 22px; margin: 30px 0 20px 0;">
                                🚗 What You Can Do Now:
                            </h2>
                            
                            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 20px 0;">
                                <tr>
                                    <td style="padding: 15px; background-color: #f8f9fa; border-left: 4px solid #c8102e; margin-bottom: 10px;">
                                        <strong style="color: #1a1a2e; font-size: 16px;">✅ Browse Live Auctions</strong><br>
                                        <span style="color: #666666; font-size: 14px;">Explore our current vehicle listings</span>
                                    </td>
                                </tr>
                                <tr><td style="height: 10px;"></td></tr>
                                <tr>
                                    <td style="padding: 15px; background-color: #f8f9fa; border-left: 4px solid #c8102e;">
                                        <strong style="color: #1a1a2e; font-size: 16px;">🏆 Place Your First Bid</strong><br>
                                        <span style="color: #666666; font-size: 14px;">Find your perfect vehicle and start bidding</span>
                                    </td>
                                </tr>
                                <tr><td style="height: 10px;"></td></tr>
                                <tr>
                                    <td style="padding: 15px; background-color: #f8f9fa; border-left: 4px solid #c8102e;">
                                        <strong style="color: #1a1a2e; font-size: 16px;">📊 Track Your Bids</strong><br>
                                        <span style="color: #666666; font-size: 14px;">Monitor your bidding activity in your dashboard</span>
                                    </td>
                                </tr>
                                <tr><td style="height: 10px;"></td></tr>
                                <tr>
                                    <td style="padding: 15px; background-color: #f8f9fa; border-left: 4px solid #c8102e;">
                                        <strong style="color: #1a1a2e; font-size: 16px;">🔔 Get Real-Time Updates</strong><br>
                                        <span style="color: #666666; font-size: 14px;">Receive notifications about your bids and auctions</span>
                                    </td>
                                </tr>
                            </table>
                            
                            <!-- Call to Action Button -->
                            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 30px 0;">
                                <tr>
                                    <td align="center">
                                        <a href="https://momentumauctions.co.za/auctions.php" style="display: inline-block; background-color: #c8102e; color: #ffffff; padding: 15px 40px; text-decoration: none; border-radius: 8px; font-size: 16px; font-weight: bold; box-shadow: 0 4px 6px rgba(200, 16, 46, 0.3);">
                                            🚀 Start Bidding Now
                                        </a>
                                    </td>
                                </tr>
                            </table>
                            
                            <h2 style="color: #1a1a2e; font-size: 22px; margin: 40px 0 20px 0;">
                                💡 Quick Tips for Success:
                            </h2>
                            
                            <ul style="color: #666666; font-size: 15px; line-height: 1.8; padding-left: 20px;">
                                <li><strong>Set a Budget:</strong> Decide your maximum bid before the auction starts</li>
                                <li><strong>Watch the Clock:</strong> Auctions end at specific times - don\'t miss out!</li>
                                <li><strong>Read Descriptions:</strong> Check vehicle details and conditions carefully</li>
                                <li><strong>Stay Updated:</strong> We\'ll email you when you\'re outbid or win</li>
                            </ul>
                            
                            <div style="background-color: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin: 30px 0;">
                                <p style="margin: 0; color: #856404; font-size: 14px;">
                                    <strong>📞 Need Help?</strong><br>
                                    Our team is here to assist you. Contact us at:<br>
                                    <strong>Email:</strong> info@momentumauctions.co.za<br>
                                    <strong>Phone:</strong> +27 10 516 0683
                                </p>
                            </div>
                            
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 30px 0 0 0;">
                                Happy bidding and welcome to the Momentum Auctions family!
                            </p>
                            
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 20px 0 0 0;">
                                Best regards,<br>
                                <strong>The Momentum Auctions Team</strong>
                            </p>
                        </td>
                    </tr>
                    
                    <!-- Footer -->
                    <tr>
                        <td style="background-color: #1a1a2e; color: #ffffff; padding: 30px 40px; text-align: center; font-size: 13px;">
                            <p style="margin: 0 0 10px 0;">
                                <strong>Momentum Auctions (Pty) Ltd</strong><br>
                                Company Registration: 2023/774786/07 | VAT: 9399106229
                            </p>
                            <p style="margin: 10px 0;">
                                53 Sterling Road, Samrand Business Park<br>
                                Centurion, Gauteng, South Africa, 0187
                            </p>
                            <p style="margin: 10px 0;">
                                📧 info@momentumauctions.co.za | 📞 +27 10 516 0683
                            </p>
                            <p style="margin: 15px 0 0 0; opacity: 0.7; font-size: 12px;">
                                © 2026 Momentum Auctions (Pty) Ltd. All rights reserved.
                            </p>
                        </td>
                    </tr>
                    
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
    ';
}

/**
 * Bid Confirmation Email Template
 * 
 * @return string HTML email template
 */
function getBidConfirmationEmailTemplate() {
    return '
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bid Confirmation</title>
</head>
<body style="margin: 0; padding: 0; font-family: Arial, sans-serif; background-color: #f4f4f4;">
    <table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f4f4f4; padding: 20px 0;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0" border="0" style="background-color: #ffffff; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                    
                    <!-- Header -->
                    <tr>
                        <td style="background-color: #ffffff; padding: 30px 40px; text-align: center; border-bottom: 3px solid #c8102e;">
                            <img src="https://momentumauctions.co.za/logo.png" alt="Momentum Auctions" style="max-width: 350px; height: auto;">
                        </td>
                    </tr>
                    
                    <!-- Status Hero -->
                    <tr>
                        <td style="background-color: [STATUS_COLOR]; padding: 30px 40px; text-align: center; color: #ffffff;">
                            <div style="font-size: 48px; margin-bottom: 10px;">[STATUS_ICON]</div>
                            <h1 style="margin: 0; font-size: 28px; font-weight: bold;">
                                [STATUS_TITLE]
                            </h1>
                            <p style="margin: 10px 0 0 0; font-size: 16px; opacity: 0.95;">
                                [STATUS_MESSAGE]
                            </p>
                        </td>
                    </tr>
                    
                    <!-- Main Content -->
                    <tr>
                        <td style="padding: 40px;">
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 0 0 20px 0;">
                                Hi <strong>[USER_NAME]</strong>,
                            </p>
                            
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 0 0 30px 0;">
                                [INTRO_LINE]
                            </p>
                            
                            <!-- Vehicle Details Card -->
                            <div style="background-color: #f8f9fa; border: 2px solid #e9ecef; border-radius: 10px; padding: 25px; margin: 20px 0;">
                                <h2 style="color: #1a1a2e; font-size: 20px; margin: 0 0 20px 0; border-bottom: 2px solid #c8102e; padding-bottom: 10px;">
                                    🚗 Vehicle Details
                                </h2>
                                
                                <p style="color: #333333; font-size: 18px; font-weight: bold; margin: 0 0 20px 0;">
                                    [VEHICLE_NAME]
                                </p>
                                
                                <table width="100%" cellpadding="0" cellspacing="0" border="0">
                                    <tr>
                                        <td width="50%" style="padding: 10px 0;">
                                            <div style="color: #666666; font-size: 13px; margin-bottom: 5px;">Your Bid Amount</div>
                                            <div style="color: #c8102e; font-size: 28px; font-weight: bold;">R[BID_AMOUNT]</div>
                                        </td>
                                        <td width="50%" style="padding: 10px 0; text-align: right;">
                                            <div style="color: #666666; font-size: 13px; margin-bottom: 5px;">Current Highest Bid</div>
                                            <div style="color: #1a1a2e; font-size: 28px; font-weight: bold;">R[CURRENT_HIGH_BID]</div>
                                        </td>
                                    </tr>
                                </table>
                                
                                <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top: 20px; padding-top: 20px; border-top: 1px solid #dee2e6;">
                                    <tr>
                                        <td width="50%" style="padding: 5px 0;">
                                            <span style="color: #666666; font-size: 14px;">Total Bids:</span>
                                            <strong style="color: #333333; font-size: 16px; margin-left: 5px;">[BID_COUNT]</strong>
                                        </td>
                                        <td width="50%" style="padding: 5px 0; text-align: right;">
                                            <span style="color: #666666; font-size: 14px;">Auction Ends:</span>
                                            <strong style="color: #333333; font-size: 16px; margin-left: 5px;">[AUCTION_END_TIME]</strong>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                            
                            <!-- Next Steps -->
                            <h2 style="color: #1a1a2e; font-size: 22px; margin: 30px 0 20px 0;">
                                📋 What Happens Next?
                            </h2>
                            
                            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 20px 0;">
                                <tr>
                                    <td style="padding: 15px; background-color: #f8f9fa; border-left: 4px solid #c8102e; margin-bottom: 10px;">
                                        <strong style="color: #1a1a2e; font-size: 16px;">🔔 Stay Alert</strong><br>
                                        <span style="color: #666666; font-size: 14px;">We\'ll notify you immediately if you\'re outbid</span>
                                    </td>
                                </tr>
                                <tr><td style="height: 10px;"></td></tr>
                                <tr>
                                    <td style="padding: 15px; background-color: #f8f9fa; border-left: 4px solid #c8102e;">
                                        <strong style="color: #1a1a2e; font-size: 16px;">⏰ Watch the Clock</strong><br>
                                        <span style="color: #666666; font-size: 14px;">Auction ends at [AUCTION_END_TIME]</span>
                                    </td>
                                </tr>
                                <tr><td style="height: 10px;"></td></tr>
                                <tr>
                                    <td style="padding: 15px; background-color: #f8f9fa; border-left: 4px solid #c8102e;">
                                        <strong style="color: #1a1a2e; font-size: 16px;">🏆 Win the Auction</strong><br>
                                        <span style="color: #666666; font-size: 14px;">If you have the highest bid when the auction ends, you win!</span>
                                    </td>
                                </tr>
                            </table>
                            
                            <!-- CTA Button -->
                            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin: 30px 0;">
                                <tr>
                                    <td align="center">
                                        <a href="[CTA_URL]" style="display: inline-block; background-color: #c8102e; color: #ffffff; padding: 15px 40px; text-decoration: none; border-radius: 8px; font-size: 16px; font-weight: bold; box-shadow: 0 4px 6px rgba(200, 16, 46, 0.3);">
                                            [CTA_LABEL]
                                        </a>
                                    </td>
                                </tr>
                            </table>
                            
                            <div style="background-color: #e7f3ff; border-left: 4px solid #007bff; padding: 15px; margin: 30px 0;">
                                <p style="margin: 0; color: #004085; font-size: 14px;">
                                    <strong>💡 Pro Tip:</strong> Keep an eye on the auction! Other bidders can place bids at any time. We recommend checking back regularly, especially as the auction nears its end.
                                </p>
                            </div>
                            
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 30px 0 0 0;">
                                Good luck with your bid!
                            </p>
                            
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 20px 0 0 0;">
                                Best regards,<br>
                                <strong>The Momentum Auctions Team</strong>
                            </p>
                        </td>
                    </tr>
                    
                    <!-- Footer -->
                    <tr>
                        <td style="background-color: #1a1a2e; color: #ffffff; padding: 30px 40px; text-align: center; font-size: 13px;">
                            <p style="margin: 0 0 10px 0;">
                                <strong>Momentum Auctions (Pty) Ltd</strong><br>
                                Company Registration: 2023/774786/07 | VAT: 9399106229
                            </p>
                            <p style="margin: 10px 0;">
                                53 Sterling Road, Samrand Business Park<br>
                                Centurion, Gauteng, South Africa, 0187
                            </p>
                            <p style="margin: 10px 0;">
                                📧 info@momentumauctions.co.za | 📞 +27 10 516 0683
                            </p>
                            <p style="margin: 15px 0 0 0; opacity: 0.7; font-size: 12px;">
                                © 2026 Momentum Auctions (Pty) Ltd. All rights reserved.
                            </p>
                        </td>
                    </tr>
                    
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
    ';
}

/**
 * Custom Email Template
 * 
 * @return string HTML email template
 */
function getCustomEmailTemplate() {
    return '
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Message from Momentum Auctions</title>
</head>
<body style="margin: 0; padding: 0; font-family: Arial, sans-serif; background-color: #f4f4f4;">
    <table width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color: #f4f4f4; padding: 20px 0;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0" border="0" style="background-color: #ffffff; border-radius: 10px; overflow: hidden; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                    
                    <!-- Header -->
                    <tr>
                        <td style="background-color: #ffffff; padding: 30px 40px; text-align: center; border-bottom: 3px solid #c8102e;">
                            <img src="https://momentumauctions.co.za/logo.png" alt="Momentum Auctions" style="max-width: 350px; height: auto;">
                        </td>
                    </tr>
                    
                    <!-- Main Content -->
                    <tr>
                        <td style="padding: 40px;">
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 0 0 20px 0;">
                                Hi <strong>[USER_NAME]</strong>,
                            </p>
                            
                            <div style="color: #333333; font-size: 16px; line-height: 1.8; margin: 20px 0;">
                                [MESSAGE_CONTENT]
                            </div>
                            
                            <p style="color: #333333; font-size: 16px; line-height: 1.6; margin: 30px 0 0 0;">
                                Best regards,<br>
                                <strong>The Momentum Auctions Team</strong>
                            </p>
                        </td>
                    </tr>
                    
                    <!-- Footer -->
                    <tr>
                        <td style="background-color: #1a1a2e; color: #ffffff; padding: 30px 40px; text-align: center; font-size: 13px;">
                            <p style="margin: 0 0 10px 0;">
                                <strong>Momentum Auctions (Pty) Ltd</strong><br>
                                Company Registration: 2023/774786/07 | VAT: 9399106229
                            </p>
                            <p style="margin: 10px 0;">
                                53 Sterling Road, Samrand Business Park<br>
                                Centurion, Gauteng, South Africa, 0187
                            </p>
                            <p style="margin: 10px 0;">
                                📧 info@momentumauctions.co.za | 📞 +27 10 516 0683
                            </p>
                            <p style="margin: 15px 0 0 0; opacity: 0.7; font-size: 12px;">
                                © 2026 Momentum Auctions (Pty) Ltd. All rights reserved.
                            </p>
                        </td>
                    </tr>
                    
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
    ';
}
?>
