<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-0134 §2 — the switch "souscrire, changer d'offre et renouveler"
 * is **open by default**.
 *
 * Until now it was closed: a customer with a running contract had no way
 * to change their plan, and the portal only said "contact us". The change
 * is a *decision*, not a formality — it is why the console keeps the
 * switch, and why the portal now shows the action on the subscription
 * page instead of hiding it in the pricing page.
 *
 * Only the **default** changes: the projects that already have a row keep
 * the value they were given. The console can close the switch again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('allow_plan_change')->default(true)->change();
        });
    }

    public function down(): void
    {
        Schema::table('portal_settings', function (Blueprint $table): void {
            $table->boolean('allow_plan_change')->default(false)->change();
        });
    }
};
