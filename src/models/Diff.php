<?php
namespace verbb\zen\models;

use verbb\zen\helpers\TextDiff;

use craft\base\Model;

class Diff extends Model
{
    // Properties
    // =========================================================================

    public mixed $oldValue = null;
    public mixed $newValue = null;


    // Public Methods
    // =========================================================================

    public function getDiffHtml(): ?string
    {
        if (is_string($this->oldValue) && is_string($this->newValue)) {
            return TextDiff::getHtml($this->oldValue, $this->newValue);
        }

        return null;
    }

}
