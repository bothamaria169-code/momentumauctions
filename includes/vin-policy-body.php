<?php
/** The VIN policy text, shared by vin-policy.php and every lot page. Set $vinH to the heading tag (default h2). */
$vinH = $vinH ?? 'h2';
?>
            <<?= $vinH ?>><i class="fa-solid fa-user-shield"></i> Privacy and security</<?= $vinH ?>>
            <p>A VIN is a unique 17-character code that identifies a specific vehicle, and in the wrong hands it can be misused. Criminals sometimes engage in
               "vehicle cloning" — copying a legitimate vehicle's VIN onto a stolen car of the same make and model, then selling it to an unsuspecting buyer.
               Publicly listing VINs makes this easier. We also protect the privacy of current and previous owners, whose details can sometimes be traced
               through VIN records. By withholding VINs from public view, we reduce the risk of identity theft, cloning, and fraud.</p>

            <<?= $vinH ?>><i class="fa-solid fa-building-shield"></i> Company policy</<?= $vinH ?>>
            <p>Many dealerships have internal rules against sharing VINs before a customer visits in person. These policies protect both the dealership and the
               customer: they ensure the vehicle is discussed in a controlled, verified setting, prevent competitors and scammers from harvesting stock information,
               and allow our team to confirm the vehicle's availability and condition before committing to specific details. We follow these practices as part
               of our commitment to responsible selling.</p>

            <<?= $vinH ?>><i class="fa-solid fa-truck-ramp-box"></i> Vehicle not yet allocated</<?= $vinH ?>>
            <p>The vehicle you see advertised may be part of a stock list rather than a single confirmed unit on our lot. In some cases, the exact unit — and
               therefore its specific VIN — has not yet been confirmed, allocated, or delivered to us. Publishing a VIN before the unit is finalised could mislead
               customers if the details change. Once the specific vehicle is confirmed, we're happy to share its VIN with serious buyers.</p>

            <<?= $vinH ?>><i class="fa-solid fa-user-xmark"></i> Preventing fraudulent activity</<?= $vinH ?>>
            <p>Sharing VINs openly online can attract fraudulent enquiries from people who are not genuine buyers — including scammers, identity thieves, and those
               attempting to misuse vehicle records. By asking you to contact us or visit in person first, we can establish that you are a genuine prospective
               buyer. This protects our business, our customers, and the integrity of the vehicle records we maintain.</p>

            <<?= $vinH ?>><i class="fa-solid fa-circle-check"></i> When we share a VIN</<?= $vinH ?>>
            <p>A VIN can only be trusted when it is provided <strong>on site</strong>, or to <strong>registered bidders</strong>, <strong>approved finance
               customers</strong>, and <strong>customers with reserved vehicles</strong>. These verified channels protect both the buyer and the dealership.
               A VIN obtained through any other channel should not be relied upon.</p>
            <div class="vin-channels">
                <?php foreach (vin_channels() as [$icon, $title, $text]): ?>
                    <div><i class="fa-solid <?= e($icon) ?>"></i><strong><?= e($title) ?></strong><span><?= e($text) ?></span></div>
                <?php endforeach; ?>
            </div>

            <<?= $vinH ?>><i class="fa-solid fa-scale-balanced"></i> The law behind this policy</<?= $vinH ?>>
            <ul class="vin-acts">
                <li><strong>Protection of Personal Information Act 4 of 2013 (POPIA)</strong> — section 19 (security safeguards) requires us to keep personal information
                    secure and confidential. Vehicle records can be traced to current and previous owners, so we limit who can see a VIN.</li>
                <li><strong>National Road Traffic Act 93 of 1996</strong> — section 68(6) makes it an offence to falsify, alter or remove a vehicle's engine or chassis number,
                    or to possess a vehicle whose numbers have been tampered with. Regulation 56A requires vehicles first registered from 1 December 2015 to carry a VIN plate —
                    which is why the VIN you can trust is the one you check on the vehicle itself.</li>
                <li><strong>Second-Hand Goods Act 6 of 2009</strong> — section 24 requires us, as a dealer, to record each vehicle's VIN, chassis and engine numbers with the
                    buyer's or seller's identity document, and to keep those records for at least five years. We share a VIN with verified buyers in the same controlled way.</li>
                <li><strong>Cybercrimes Act 19 of 2020</strong> — section 8 makes it an offence to use data to misrepresent and defraud. We report any attempt to misuse our
                    listings or vehicle records.</li>
            </ul>
            <p class="help">A plain-language summary for your information — not legal advice.</p>

            <<?= $vinH ?>><i class="fa-solid fa-magnifying-glass"></i> Verify us with confidence</<?= $vinH ?>>
            <p>We understand you may want to confirm a vehicle's history and our legitimacy. You are always welcome to do a background check on our company for
               authenticity — we encourage it: <strong>Momentum Auctions (Pty) Ltd</strong>, registration no. <?= e(COMPANY_REG_NO) ?>, VAT no.
               <?= e(COMPANY_TAX_NO) ?>, <?= e(COMPANY_ADDRESS) ?>. If you'd like the VIN for a specific vehicle, please contact us or visit us in person, and our team will be
               happy to assist you.</p>
