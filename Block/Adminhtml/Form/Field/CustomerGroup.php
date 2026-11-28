<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Block\Adminhtml\Form\Field;

use Magento\Customer\Model\Customer\Attribute\Source\GroupSourceLoggedInOnlyInterface;
use Magento\Framework\View\Element\Context;
use Magento\Framework\View\Element\Html\Select;

/**
 * Customer group drop-down of a rate row; guests are left out, they neither earn nor spend points.
 */
class CustomerGroup extends Select
{
    /**
     * @param Context $context
     * @param GroupSourceLoggedInOnlyInterface $groups
     * @param array<string,mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly GroupSourceLoggedInOnlyInterface $groups,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Name of the field, as the dynamic rows give it.
     *
     * @param string $value
     * @return $this
     */
    public function setInputName($value)
    {
        $this->setName($value);
        return $this;
    }

    /**
     * @inheritdoc
     */
    protected function _toHtml()
    {
        if (!$this->getOptions()) {
            $this->setOptions($this->groups->toOptionArray());
        }
        return parent::_toHtml();
    }
}
