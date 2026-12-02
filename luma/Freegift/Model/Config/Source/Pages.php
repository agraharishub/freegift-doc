<?php
/**
 * Eighteentec_Freegift
 *
 * @copyright Copyright (c) 18th Digitech
 */
declare(strict_types=1);

namespace Eighteentec\Freegift\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Pages implements OptionSourceInterface
{
    public const HOME = 'home';
    public const CATEGORY = 'category';
    public const PRODUCT = 'product';
    public const CART = 'cart';
    public const OTHER = 'other';

    /**
     * @inheritDoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => self::HOME, 'label' => __('Home Page')],
            ['value' => self::CATEGORY, 'label' => __('Category Page')],
            ['value' => self::PRODUCT, 'label' => __('Product Detail Page')],
            ['value' => self::CART, 'label' => __('Cart Page')],
            ['value' => self::OTHER, 'label' => __('All Other Pages')],
        ];
    }
}
