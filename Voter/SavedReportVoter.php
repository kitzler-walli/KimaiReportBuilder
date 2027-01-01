<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Voter;

use App\Entity\User;
use App\Security\RolePermissionManager;
use KimaiPlugin\ReportBuilderBundle\Entity\SavedReport;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Decides who may open, change or delete a saved report definition.
 *
 * @extends Voter<string, SavedReport>
 */
final class SavedReportVoter extends Voter
{
    public const VIEW = 'view';
    public const EDIT = 'edit';
    public const DELETE = 'delete';

    public function __construct(private readonly RolePermissionManager $permissions)
    {
    }

    public function supportsAttribute(string $attribute): bool
    {
        return \in_array($attribute, [self::VIEW, self::EDIT, self::DELETE], true);
    }

    public function supportsType(string $subjectType): bool
    {
        return str_contains($subjectType, SavedReport::class);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof SavedReport && $this->supportsAttribute($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        if (!($user instanceof User) || !($subject instanceof SavedReport)) {
            return false;
        }

        if ($this->permissions->hasRolePermission($user, 'manage_custom_report')) {
            return true;
        }

        if ($attribute === self::VIEW) {
            if (!$this->permissions->hasRolePermission($user, 'view_custom_report')) {
                return false;
            }

            return $subject->isOwnedBy($user) || $subject->isSharedWith($user);
        }

        // edit + delete: only your own reports
        return $subject->isOwnedBy($user) && $this->permissions->hasRolePermission($user, 'create_custom_report');
    }
}
