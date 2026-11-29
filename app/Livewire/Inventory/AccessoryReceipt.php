<?php

namespace App\Livewire\Inventory;

use App\Domain\Purchases\PurchaseService;
use App\Livewire\Purchases\PurchaseForm;
use App\Models\Purchase;
use App\Support\UnitContext;
use Livewire\Attributes\Locked;

class AccessoryReceipt extends PurchaseForm
{
    public string $unitId = '';

    #[Locked]
    public bool $accessoryOnly = true;

    #[Locked]
    public bool $embedded = true;

    #[Locked]
    public int $receivingUnitId;

    public function mount(UnitContext $unitContext): void
    {
        parent::mount($unitContext);
        $this->receivingUnitId = (int) $this->unitId;
        $this->entryType = 'ACCESSORY';
        $this->lines = [];
        $this->addAccessoryLine();
    }

    public function save(PurchaseService $purchases): void
    {
        abort_unless((int) $this->unitId === $this->receivingUnitId, 422);
        $this->validate(['supplierName' => 'required|string|max:180', 'lines.*.line_type' => 'required|in:ACCESSORY']);
        parent::save($purchases);
    }

    protected function afterPurchaseSaved(Purchase $purchase): void
    {
        $this->dispatch('accessory-batch-saved', purchaseId: $purchase->id);
    }
}
