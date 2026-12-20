<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** No display-name matching and no shared role grants. IDs must be verified by the operator. */
final class CnyGrantSettingsCommand extends Command
{
    protected $signature='cny:grant-settings {afzali_id} {dastamooz_id} {--apply : Confirm the two verified ERP account IDs}';
    protected $description='Preview or grant direct CNY management access to the two specified ERP accounts';

    public function handle(): int
    {
        $ids=[$this->argument('afzali_id'),$this->argument('dastamooz_id')];
        if (count(array_unique($ids))!==2 || array_filter($ids,fn($id)=>!ctype_digit((string)$id) || (int)$id<1)) {
            $this->error('Provide two distinct positive ERP user IDs.'); return self::FAILURE;
        }
        $users=User::activeErpUsers()->whereIn('id',$ids)->get();
        $permission=DB::table('permissions')->where('key','page.settings.cny_pricing')->value('id');
        if ($users->count()!==2 || !$permission) { $this->error('Both accounts must be active ERP users. Run permissions:sync first.'); return self::FAILURE; }
        $this->table(['ID','Name','Username'],$users->map(fn($user)=>[$user->id,$user->name,$user->username])->all());
        if (!$this->option('apply')) { $this->warn('Preview only. Verify these identities, then rerun with --apply.'); return self::SUCCESS; }
        DB::transaction(function()use($users,$permission){ foreach($users as $user)$user->permissions()->syncWithoutDetaching([$permission]); });
        $this->info('Direct permission granted. No role memberships changed.'); return self::SUCCESS;
    }
}
