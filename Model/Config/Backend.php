<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Config;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class Backend extends Value
{
    public function beforeSave()
    {
        $path = implode('/', array_slice(explode('/', (string)$this->getPath()), -2));
        if (!is_scalar($this->getValue()) && $this->getValue() !== null) {
            throw new LocalizedException(__('Please use a plain text value for %1.', $path));
        }
        $value = trim((string)$this->getValue());
        if (!Rules::valid($path, $value)) {
            throw new LocalizedException(__('Check the value for %1 and follow the format shown below the field.', $path));
        }
        $this->setValue($value);
        return parent::beforeSave();
    }

    public function afterSave()
    {
        if ($this->isValueChanged()) {
            $this->cacheTypeList->invalidate('full_page');
        }
        return parent::afterSave();
    }

    public function afterDelete()
    {
        $this->cacheTypeList->invalidate('full_page');
        return parent::afterDelete();
    }
}
