<?php

use App\Actions\Setup\CreateAssignedViews;
use Illuminate\Database\Migrations\Migration;

// „Meine Items“ is gone (WEBU-250): every active person gets the view „Mir zugewiesen“ with a star, once.
return new class extends Migration
{
    public function up(): void
    {
        CreateAssignedViews::run();
    }

    public function down(): void
    {
        // the views belong to the people now
    }
};
