<?php

/*
| The alarm for verification codes that do not reach patients: the mail.
*/

return [
    'mail' => [
        'subject' => '⚠️ Elayadah: verification codes are not reaching patients (:channel)',
        'channel' => 'Channel: :channel',
        'lead' => 'Patients are asking for a verification code when booking and nobody types it, which usually means the messages are not arriving.',
        'since' => 'Since: :time (Cairo time)',
        'counts' => ':codes codes to :phones numbers, none typed.',
        'refused' => ':count of them were refused by the SMS provider outright.',
        'clinic' => ':name: :codes codes',
        'last_typed' => 'Last code typed: :time',
        'what_to_do' => 'Check the SMS provider\'s dashboard and contact them. If it continues, turn off the code request on the system settings page so patients can book.',
        'what_to_do_whatsapp' => 'Check the WhatsApp number and the activation code template in WhatsApp Manager. If SMS is on, make it the channel patients see on the system settings page until this is fixed.',
        'open_settings' => 'Open system settings',
        'footer' => 'No further mail until codes work again.',

        'recovered_subject' => '✅ Elayadah: verification codes are arriving again (:channel)',
        'recovered_lead' => 'A patient typed a code at :time, so messages on :channel are arriving again.',
        'recovered_since' => 'The problem started at :time.',
        'closed_subject' => '☑️ Elayadah: the verification code alarm (:channel) was closed by hand',
        'closed_lead' => ':name closed the alarm at :time. No patient has typed a code on :channel since the problem started.',
        'closed_reopens' => 'If messages still do not arrive, a new alarm opens once new codes go untyped.',
        'recovered_check' => 'If you turned off the code request during the problem, you can turn it back on from the system settings page.',
    ],

    'whatsapp' => [
        'channel' => '(on :channel)',
        'closed_by_hand' => '(closed by an admin)',
    ],
];
