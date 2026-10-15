<?php
// ============================================================
// faq-data.php — the single source of truth for the FAQ page.
// faq.php renders from this array AND builds the FAQPage JSON-LD
// from it, so the schema can never drift from what a visitor sees
// (Google requires the answer text to be visible on the page).
// ============================================================

return [
    ['cat' => 'bidding', 'tag' => 'Bidding',
     'q'   => 'How can you purchase a vehicle?',
     'a'   => 'We offer two ways which can get you driving with us: auction bidding or get it before auction at a bargain price at the remaining balance due on it as stipulated.'],

    ['cat' => 'payment', 'tag' => 'Payment',
     'q'   => 'On Pre-Auction is there any additional fee?',
     'a'   => 'You will purchase the vehicle at that exact advertised amount. This offer applies on given duration by court and banks.'],

    ['cat' => 'bidding', 'tag' => 'Bidding',
     'q'   => 'Is it possible to purchase before the auction date?',
     'a'   => 'First time buyers are to be created a client\'s profile which will enable them to obtain their FICA booking reference as the authentic code will also be required as you would have been classified as the potential buyer, seizing the vehicle for the remaining balance due without Balloon or hidden costs.'],

    ['cat' => 'vehicles', 'tag' => 'Vehicles',
     'q'   => 'Are these damaged vehicles?',
     'a'   => 'No, all our vehicles undergo Dekra Inspection. Hence you are allowed to bring your own trusted third party to help inspect.'],

    ['cat' => 'payment', 'tag' => 'Payment',
     'q'   => 'Why is the vehicle so affordable?',
     'a'   => 'We do not stock or buy our vehicles. We get our vehicles from the banks, meaning we do not price our vehicles. That would be the outstanding amount the previous owner was owing the bank, which can also be classified as the "Start Bidding Price" on the day of auction proceedings.'],

    ['cat' => 'payment', 'tag' => 'Payment',
     'q'   => 'Is there any money to be paid prior to viewing?',
     'a'   => 'Only on Pre-Auction deals, there is a commitment charged to convince the auction management that we do have an interested potential client. You then can receive your BUYERS CODE authorizing them to release the vehicle from the auction warehouse.'],

    ['cat' => 'account', 'tag' => 'Account',
     'q'   => 'What is a buyer\'s code?',
     'a'   => 'A buyers code is a code sent to clients purchasing vehicles. Once the company receives your funds, automatically the system kicks out an OTP message which will gain you entry upon arrival as it will also allocate your appointment booking time. The buyers code enables us to dispatch a vehicle from our warehouse to the head office. DO NOT LOSE OR DELETE AS IT WILL BE YOUR ACCESS PASS AT THE PREMISES.'],

    ['cat' => 'account', 'tag' => 'Account',
     'q'   => 'If I am not happy with the vehicle nor the service of the company?',
     'a'   => 'Your funds are 100% refundable before you leave the premises. You can choose an alternative if we do have alternative vehicles that might catch your interest.'],

    ['cat' => 'account', 'tag' => 'Account',
     'q'   => 'How do I know I am at the safe corporation?',
     'a'   => 'We have a transparency policy that allows us to send validation business documents to validate the authenticity of the company prior to conducting business.'],

    ['cat' => 'account', 'tag' => 'Account',
     'q'   => 'How to register for auction?',
     'a'   => 'You can register to bid on an auction online or contact your friendly Sales team before the scheduled date. It\'s a quick and easy process. A once-off registration deposit of is required — it covers bidding on any vehicle, and it is refundable.'],

    ['cat' => 'bidding', 'tag' => 'Bidding',
     'q'   => 'Is buying a car on auction worthwhile?',
     'a'   => 'Buying a used car is always a risk. But at an auction with other bidders vying for the same wheels, you have just a few moments to decide. Prior to auction day, view available cars. Full list becomes available at least a week before the scheduled auction date.'],

    ['cat' => 'payment', 'tag' => 'Payment',
     'q'   => 'Can I get financed on your vehicle?',
     'a'   => 'There are different types of classified vehicles in terms of being structured as category (A) and category (B). Some are available for finance, although not from a zero slate.'],

    ['cat' => 'payment', 'tag' => 'Payment',
     'q'   => 'At what rating should my credit score be to be considered for finance?',
     'a'   => 'Between 760 and 899, you are very good and likely to receive better than average interest rates from finance houses. Zero deposit may be available.'],

];
