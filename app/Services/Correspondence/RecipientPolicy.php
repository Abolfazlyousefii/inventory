<?php

namespace App\Services\Correspondence;

use App\Models\User;
use App\Services\Personnel\OrganizationHierarchy;
use App\Support\ArchivedUsers;
use Illuminate\Support\Collection;

/**
 * Central policy for choosing correspondence recipients from the live organization chart.
 * Historical letter access is intentionally handled by LetterPolicy and is not changed here.
 */
final class RecipientPolicy
{
    /** All management tiers may correspond with one another across departments. */
    private const MANAGEMENT_LEVELS = [
        'ceo',
        'executive_manager',
        'internal_manager',
        'department_manager',
        'supervisor',
    ];

    /** Only the direct unit manager and supervisor are staff-facing management contacts. */
    private const UNIT_MANAGEMENT_LEVELS = [
        'department_manager',
        'supervisor',
    ];

    public function __construct(private readonly OrganizationHierarchy $hierarchy) {}

    /** Active ERP administrators are exempt from the chart requirement for directive priority only. */
    public function canIssueDirective(User $actor): bool
    {
        $current = User::query()->whereKey($actor->id)
            ->first(['id', 'organization_level', 'is_active', 'can_access_erp', 'show_in_organization_chart']);

        if (! Eligibility::allows($current)) {
            return false;
        }

        return $current->isAdministrator()
            || ((bool) $current->show_in_organization_chart
                && $this->isManagement((string) $current->organization_level));
    }

    /** Return only active, chart-visible people whom the actor may address. */
    public function availableTo(User $actor): Collection
    {
        $people = $this->peopleSnapshot();
        $sender = $people->get($actor->id);

        if (! $sender || ! Eligibility::allows($sender) || ! $sender->show_in_organization_chart) {
            return collect();
        }

        return $people
            ->filter(fn (User $recipient) => ! ArchivedUsers::contains($recipient->id)
                && $this->allowsFromSnapshot($sender, $recipient, $people))
            ->sortBy('name')
            ->values();
    }

    /**
     * Return names/identifiers for any submitted recipient that violates the current chart.
     * This is used by the write service, so crafted HTTP requests cannot bypass the picker.
     *
     * @return array<int, string>
     */
    public function invalidRecipientNames(User $actor, array $recipientIds): array
    {
        $people = $this->peopleSnapshot();
        $sender = $people->get($actor->id);
        $invalid = [];

        foreach (array_values(array_unique(array_map('intval', $recipientIds))) as $id) {
            $recipient = $people->get($id);
            if (! $sender || ! $recipient || ! $this->allowsFromSnapshot($sender, $recipient, $people)) {
                $invalid[] = ArchivedUsers::display($id, $recipient?->name) ?: 'شناسه '.$id;
            }
        }

        return $invalid;
    }

    private function allowsFromSnapshot(?User $sender, User $recipient, Collection $people): bool
    {
        if (! $sender
            || (int) $sender->id === (int) $recipient->id
            || ! Eligibility::allows($sender)
            || ! Eligibility::allows($recipient)
            || ! $sender->show_in_organization_chart
            || ! $recipient->show_in_organization_chart) {
            return false;
        }

        // This is an outbound grant only. Both accounts must still pass the chart checks above.
        if (in_array((int) $sender->id, config('correspondence.all_recipient_sender_ids', []), true)) {
            return true;
        }

        $senderLevel = (string) $sender->organization_level;
        $recipientLevel = (string) $recipient->organization_level;

        $exceptions = config('correspondence.recipient_exceptions', []);
        if (in_array((int) $recipient->id, array_map('intval', $exceptions[(int) $sender->id] ?? []), true)) {
            return true;
        }

        $managementContacts = config('correspondence.management_contact_ids', []);
        $senderCanAddressManagement = $this->isManagement($senderLevel)
            || in_array((int) $sender->id, $managementContacts, true);
        $recipientCanAddressManagement = $this->isManagement($recipientLevel)
            || in_array((int) $recipient->id, $managementContacts, true);

        if ($senderCanAddressManagement && $recipientCanAddressManagement) {
            return true;
        }

        // Staff may communicate with every active colleague in the same unit.
        if ($senderLevel === 'staff' && $recipientLevel === 'staff') {
            return $this->sameDepartment($sender, $recipient);
        }

        // Staff may write upward only to their own unit manager/supervisor in the chart.
        if ($senderLevel === 'staff' && $this->isUnitManager($recipientLevel)) {
            return $this->sameDepartment($sender, $recipient)
                && $this->hierarchy->isInTeamFrom($recipient, $sender, $people);
        }

        // A unit manager/supervisor may write to staff in their own reporting branch.
        if ($this->isUnitManager($senderLevel) && $recipientLevel === 'staff') {
            return $this->sameDepartment($sender, $recipient)
                && $this->hierarchy->isInTeamFrom($sender, $recipient, $people);
        }

        return false;
    }

    private function isManagement(string $level): bool
    {
        return in_array($level, self::MANAGEMENT_LEVELS, true);
    }

    private function isUnitManager(string $level): bool
    {
        return in_array($level, self::UNIT_MANAGEMENT_LEVELS, true);
    }

    private function sameDepartment(User $first, User $second): bool
    {
        $left = $this->normalizeDepartment($first->department);
        $right = $this->normalizeDepartment($second->department);

        // Unknown unit is never treated as a shared unit.
        return $left !== '' && $right !== '' && hash_equals($left, $right);
    }

    private function normalizeDepartment(?string $department): string
    {
        $value = trim((string) $department);
        $value = str_replace(["\u{200c}", 'ي', 'ك'], [' ', 'ی', 'ک'], $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value), 'UTF-8');
    }

    private function peopleSnapshot(): Collection
    {
        // Always read the current chart; service instances can outlive a request.
        return User::query()
            ->get([
                'id',
                'name',
                'manager_id',
                'department',
                'position',
                'organization_level',
                'is_active',
                'can_access_erp',
                'show_in_organization_chart',
            ])
            ->keyBy('id');
    }
}
