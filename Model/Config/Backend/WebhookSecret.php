<?php

namespace Pstk\Paystack\Model\Config\Backend;

use Magento\Framework\Phrase;
use Pstk\Paystack\Gateway\RestrictedKey\KeyFormat;

class WebhookSecret extends Credential
{
    /**
     * @param string $value
     * @return Phrase|null
     */
    protected function validateNew(
        #[\SensitiveParameter]
        string $value
    ): ?Phrase {
        if (KeyFormat::isWebhookSecret($value)) {
            return null;
        }

        return __(
            'This is not a Paystack webhook signing secret. Signing secrets start with whsec_. '
            . 'Copy the full, unmasked secret from your Paystack Dashboard: '
            . 'Developers > API configuration > Webhook signing secret.'
        );
    }
}
