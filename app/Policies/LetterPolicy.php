<?php

namespace App\Policies;

use App\Models\Letter;
use App\Models\User;
use App\Services\Correspondence\Eligibility;

class LetterPolicy
{
    public function viewAny(User $user): bool { return Eligibility::allows($user); }
    public function create(User $user): bool { return $this->viewAny($user); }
    public function view(User $user, Letter $letter): bool
    {
        return $this->viewAny($user) && ((int) $letter->sender_id === (int) $user->id || ($letter->sent_at && $letter->mailboxes()->where('user_id', $user->id)->exists()));
    }
    public function update(User $user, Letter $letter): bool { return $this->viewAny($user) && $letter->editableBy($user); }
    public function updateRecipients(User $user, Letter $letter): bool
    {
        return $this->viewAny($user) && $letter->sent_at !== null && (int) $letter->sender_id === (int) $user->id;
    }
    public function delete(User $user, Letter $letter): bool { return $this->update($user, $letter) && !$letter->sent_at; }
    public function participate(User $user, Letter $letter): bool { return $this->view($user, $letter) && $letter->sent_at !== null && $letter->closed_at === null; }
    public function close(User $user, Letter $letter): bool { return $this->participate($user, $letter) && (int) $letter->sender_id === (int) $user->id; }
}
