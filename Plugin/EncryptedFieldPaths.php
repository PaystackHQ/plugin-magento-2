<?php

namespace Pstk\Paystack\Plugin;

use Magento\Config\Model\Config\Backend\Encrypted;
use Magento\Config\Model\Config\Structure;
use Pstk\Paystack\Model\Config\Backend\ApiKey;
use Pstk\Paystack\Model\Config\Backend\WebhookSecret;

/**
 * Magento matches backend models by exact class name, so lookups for encrypted fields miss subclasses.
 */
class EncryptedFieldPaths
{
    private const BACKEND_MODELS = [
        ApiKey::class,
        WebhookSecret::class,
    ];

    /**
     * @param Structure $subject
     * @param array $result
     * @param string $attributeName
     * @param mixed $attributeValue
     * @return array
     */
    public function afterGetFieldPathsByAttribute(
        Structure $subject,
        array $result,
        $attributeName,
        $attributeValue
    ) {
        if ($attributeName !== 'backend_model'
            || !is_string($attributeValue)
            || ltrim($attributeValue, '\\') !== Encrypted::class
        ) {
            return $result;
        }

        foreach (self::BACKEND_MODELS as $backendModel) {
            $result = array_merge($result, $subject->getFieldPathsByAttribute($attributeName, $backendModel));
        }

        return array_values(array_unique($result));
    }
}
