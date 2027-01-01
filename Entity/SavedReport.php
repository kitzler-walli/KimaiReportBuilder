<?php

/*
 * This file is part of the "ReportBuilderBundle" for Kimai.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ReportBuilderBundle\Entity;

use App\Entity\Team;
use App\Entity\User;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use KimaiPlugin\ReportBuilderBundle\Model\ReportSettings;
use KimaiPlugin\ReportBuilderBundle\Repository\SavedReportRepository;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * A saved report definition. It only stores WHAT should be reported, the data is
 * calculated every time the report is opened, with the permissions of the viewer.
 */
#[ORM\Table(name: 'kimai2_report_builder_reports')]
#[ORM\Entity(repositoryClass: SavedReportRepository::class)]
class SavedReport
{
    public const VISIBILITY_PRIVATE = 'private';
    public const VISIBILITY_TEAMS = 'teams';
    public const VISIBILITY_ALL = 'all';

    #[ORM\Column(name: 'id', type: Types::INTEGER)]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    #[Assert\NotNull]
    private ?User $owner = null;

    #[ORM\Column(name: 'name', type: Types::STRING, length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private ?string $name = null;

    #[ORM\Column(name: 'description', type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(name: 'visibility', type: Types::STRING, length: 10)]
    #[Assert\Choice(choices: [self::VISIBILITY_PRIVATE, self::VISIBILITY_TEAMS, self::VISIBILITY_ALL])]
    private string $visibility = self::VISIBILITY_PRIVATE;

    /**
     * @var Collection<int, Team>
     */
    #[ORM\JoinTable(name: 'kimai2_report_builder_reports_teams')]
    #[ORM\JoinColumn(name: 'report_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'team_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\ManyToMany(targetEntity: Team::class)]
    private Collection $teams;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(name: 'settings', type: Types::JSON)]
    private array $settings = [];

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_MUTABLE)]
    private \DateTime $createdAt;

    #[ORM\Column(name: 'modified_at', type: Types::DATETIME_MUTABLE)]
    private \DateTime $modifiedAt;

    /**
     * Not persisted: the settings as object, used by the edit form.
     */
    #[Assert\Valid]
    private ?ReportSettings $settingsModel = null;

    public function __construct()
    {
        $this->teams = new ArrayCollection();
        $this->createdAt = new \DateTime();
        $this->modifiedAt = new \DateTime();
    }

    public function __clone()
    {
        if ($this->id !== null) {
            $this->id = null;
            $this->teams = new ArrayCollection($this->teams->toArray());
            $this->createdAt = new \DateTime();
            $this->modifiedAt = new \DateTime();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(User $owner): void
    {
        $this->owner = $owner;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getVisibility(): string
    {
        return $this->visibility;
    }

    public function setVisibility(string $visibility): void
    {
        $this->visibility = $visibility;
    }

    /**
     * @return Collection<int, Team>
     */
    public function getTeams(): Collection
    {
        return $this->teams;
    }

    public function addTeam(Team $team): void
    {
        if (!$this->teams->contains($team)) {
            $this->teams->add($team);
        }
    }

    public function removeTeam(Team $team): void
    {
        $this->teams->removeElement($team);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return $this->settings;
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function setSettings(array $settings): void
    {
        $this->settings = $settings;
        $this->modifiedAt = new \DateTime();
    }

    public function getSettingsModel(): ?ReportSettings
    {
        return $this->settingsModel;
    }

    public function setSettingsModel(?ReportSettings $settingsModel): void
    {
        $this->settingsModel = $settingsModel;
    }

    public function getCreatedAt(): \DateTime
    {
        return $this->createdAt;
    }

    public function getModifiedAt(): \DateTime
    {
        return $this->modifiedAt;
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->owner !== null && $this->owner->getId() === $user->getId();
    }

    /**
     * Whether the report DEFINITION is shared with the given user.
     * This says nothing about the data, which is always limited to what the viewer is allowed to see.
     */
    public function isSharedWith(User $user): bool
    {
        if ($this->visibility === self::VISIBILITY_ALL) {
            return true;
        }

        if ($this->visibility === self::VISIBILITY_TEAMS) {
            foreach ($this->teams as $team) {
                if ($user->isInTeam($team)) {
                    return true;
                }
            }
        }

        return false;
    }
}
