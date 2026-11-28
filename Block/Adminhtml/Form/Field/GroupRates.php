<?php
declare(strict_types=1);

namespace MageOS\Loyalty\Block\Adminhtml\Form\Field;

use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\DataObject;

/**
 * Rows of earning and conversion rates by customer group; an empty cell keeps the rate of the website.
 */
class GroupRates extends AbstractFieldArray
{
    /**
     * @var CustomerGroup|null
     */
    private ?CustomerGroup $groupRenderer = null;

    /**
     * @inheritdoc
     */
    protected function _prepareToRender()
    {
        $this->addColumn('customer_group_id', ['label' => __('Customer Group'), 'renderer' => $this->groups()]);
        $rate = ['class' => 'validate-number validate-zero-or-greater admin__control-text'];
        $this->addColumn('points_per_unit', ['label' => __('Points Earned per Currency Unit')] + $rate);
        $this->addColumn('point_value', ['label' => __('Value of One Point')] + $rate);
        $this->_addAfter = false;
        $this->_addButtonLabel = (string) __('Add Rate');
    }

    /**
     * Select the row's customer group.
     *
     * @param DataObject $row
     */
    protected function _prepareArrayRow(DataObject $row): void
    {
        $hash = $this->groups()->calcOptionHash((string) $row->getData('customer_group_id'));
        $row->setData('option_extra_attrs', ['option_' . $hash => 'selected="selected"']);
    }

    /**
     * Customer group drop-down, created once.
     */
    private function groups(): CustomerGroup
    {
        if ($this->groupRenderer === null) {
            $this->groupRenderer = $this->getLayout()->createBlock(
                CustomerGroup::class,
                '',
                ['data' => ['is_render_to_js_template' => true]]
            );
            $this->groupRenderer->setClass('admin__control-select');
        }
        return $this->groupRenderer;
    }
}
