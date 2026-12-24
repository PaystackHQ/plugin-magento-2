<?php

namespace Pstk\Paystack\Model\Config\Backend;

use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * Encrypted Paystack credential that is validated only when a new value is entered.
 */
abstract class Credential extends Encrypted
{
    /**
     * @return void
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $value = $this->getValue();
        if ($value !== null && !is_scalar($value)) {
            throw $this->refusal(__('The Paystack credential must be a single text value.'));
        }

        // Written back first: the parent would otherwise encrypt a padded "******" over the saved value.
        $value = trim((string) $value);
        $this->setValue($value);

        // An unchanged value is never re-validated: app:config:import resubmits locked values.
        if ($value !== ''
            && !preg_match('/\A\*+\z/', $value)
            && $value !== trim($this->getOldValue())
        ) {
            $reason = $this->validateNew($value);
            if ($reason !== null) {
                throw $this->refusal($reason);
            }
        }

        parent::beforeSave();
    }

    /**
     * @return string 'test' or 'live', from the name of the field being saved
     */
    protected function fieldMode(): string
    {
        // Core also exposes these fields as payment_us/..., payment_gb/... and so on.
        return strpos((string) $this->getPath(), '/live_') !== false ? 'live' : 'test';
    }

    /**
     * @param Phrase $reason Must not contain the submitted value
     * @return LocalizedException
     */
    private function refusal(Phrase $reason): LocalizedException
    {
        // "Use Default" deletions are committed before beforeSave() runs, so a refusal cannot undo them.
        return new LocalizedException(__(
            '%1 Nothing you entered in this save was kept, including other fields, so enter everything again when '
            . 'you retry. In the admin, any "Use Default" or "Use system value" box you ticked was still applied.',
            $reason
        ));
    }

    /**
     * @param string $value
     * @return Phrase|null Why the value is refused, or null when it is acceptable
     */
    abstract protected function validateNew(
        #[\SensitiveParameter]
        string $value
    ): ?Phrase;
}
