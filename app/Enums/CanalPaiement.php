<?php

namespace App\Enums;

enum CanalPaiement: string
{
    case Application = 'Application';
    case Agent = 'Agent';
    case Ussd = 'USSD';
    case WhatsApp = 'WhatsApp';
}
