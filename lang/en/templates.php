<?php

return [
    'labels' => [
        'balance_update' => 'Balance update',
        'gentle_reminder' => 'Gentle reminder',
        'firm_reminder' => 'Overdue reminder',
        'receipt_thanks' => 'Thank you for recorded payment',
        'hardship_request' => 'Request a pause',
        'forgiveness_notice' => 'Recorded forgiveness',
        'share_invite' => 'Share invitation',
    ],
    'balance_update' => 'Hi :name, my records for :purpose show: :position. Could we check these details together?',
    'gentle_reminder' => 'Hi :name, my records show :amount still outstanding from you for :purpose (final due date: :due). Could we confirm the payment arrangements?',
    'firm_reminder' => 'Hi :name, my records show :amount outstanding from you for :purpose, with a final due date of :due. Please let me know when we can resolve this.',
    'receipt_thanks' => 'Thank you, :name. I recorded receiving :amount on :date for :purpose.',
    'hardship_request' => 'Hi :name, my records show I owe you :amount for :purpose (final due date: :due). I am having difficulty paying. Could we discuss a pause or a new date?',
    'forgiveness_notice' => 'Hi :name, my records for :purpose show a forgiveness entry of :amount dated :date. Could we confirm the updated position?',
    'share_invite' => 'Hi :name, please review the promise record for :purpose: :share_url',
    'zero_balance' => 'no outstanding balance',
    'payable_balance' => 'I owe you :amount',
    'receivable_balance' => 'you owe me :amount',
    'no_due_date' => 'not set',
    'unavailable' => 'A direct message requires one unambiguous counterparty and an unsplit money obligation.',
];
