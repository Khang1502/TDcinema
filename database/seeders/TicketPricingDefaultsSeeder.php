<?php

namespace Database\Seeders;

use App\Models\TicketPriceRule;
use Illuminate\Database\Seeder;

class TicketPricingDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        // Match the business condition so changing a rule's name or amount
        // does not cause a second default to be created on the next seed.
        $existing = TicketPriceRule::query()->get();
        foreach ([
            ['Phụ thu ngày lễ Việt Nam', '40000.00', 100, ['vietnam_holiday' => true]],
            ['Phụ thu cuối tuần', '30000.00', 90, ['weekend' => true]],
        ] as [$name, $amount, $priority, $conditions]) {
            if ($existing->contains(fn (TicketPriceRule $rule) => $rule->effect === 'surcharge'
                && $rule->conditions === $conditions)) {
                continue;
            }
            $existing->push(TicketPriceRule::create([
                'name' => $name, 'effect' => 'surcharge', 'amount' => $amount,
                'priority' => $priority, 'stackable' => false, 'active' => true,
                'conditions' => $conditions,
            ]));
        }
    }
}
