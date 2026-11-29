<?php

namespace App\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Delete;
use App\Repository\ComplianceActivityRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ComplianceActivityRepository::class)]
#[ApiFilter(SearchFilter::class, properties: ['areaAssignment' => 'exact'])]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(
            security: "is_granted('ROLE_PROGRAM_HEAD') or is_granted('ROLE_AREA_COORDINATOR') or is_granted('ROLE_QUAMC_ADMIN')",
            securityPostDenormalize: "is_granted('ACTIVITY_WRITE', object)",
        ),
        new Patch(
            security: "is_granted('ACTIVITY_PATCH', object)",
            securityPostDenormalize: "is_granted('ACTIVITY_PATCH', object)",
        ),
        new Delete(security: "is_granted('ROLE_QUAMC_ADMIN') or (is_granted('ROLE_PROGRAM_HEAD') and is_granted('ACTIVITY_WRITE', object))"),
    ],
    normalizationContext: ['groups' => ['activity:read']],
    denormalizationContext: ['groups' => ['activity:write']],
)]
class ComplianceActivity
{
    public const STATE_DRAFT = 'draft';
    public const STATE_SUBMITTED = 'submitted';
    public const STATE_UNDER_REVIEW = 'under_review';
    public const STATE_NEEDS_REVISION = 'needs_revision';
    public const STATE_APPROVED = 'approved';
    public const STATE_COMPLETED = 'completed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['activity:read', 'assignment:read', 'cycle:read', 'evidence:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AreaAssignment::class, inversedBy: 'complianceActivities')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    #[Groups(['activity:read', 'activity:write'])]
    private ?AreaAssignment $areaAssignment = null;

    #[ORM\Column(length: 300)]
    #[Assert\NotBlank]
    #[Groups(['activity:read', 'cycle:read', 'activity:write'])]
    private ?string $title = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['activity:read', 'cycle:read', 'activity:write'])]
    private ?string $description = null;

    #[ORM\Column(type: 'date')]
    #[Assert\NotNull]
    #[Groups(['activity:read', 'cycle:read', 'activity:write'])]
    private ?\DateTimeInterface $startDate = null;

    #[ORM\Column(type: 'date')]
    #[Assert\NotNull]
    #[Groups(['activity:read', 'cycle:read', 'activity:write'])]
    private ?\DateTimeInterface $endDate = null;

    #[ORM\Column(length: 30)]
    #[Groups(['activity:read', 'cycle:read'])]
    private string $state = self::STATE_DRAFT;

    /** Transition to apply: submit | start_review | request_revision | approve | complete | reopen */
    #[Groups(['activity:write'])]
    private ?string $transition = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['activity:read', 'cycle:read', 'activity:write'])]
    private ?string $iaComments = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['activity:read', 'cycle:read', 'activity:write'])]
    private ?string $reopenReason = null;

    private bool $reopenReasonProvided = false;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Groups(['activity:read'])]
    private ?User $createdBy = null;

    #[ORM\OneToMany(targetEntity: Evidence::class, mappedBy: 'activity', cascade: ['remove'])]
    #[Groups(['activity:read', 'assignment:read'])]
    private Collection $evidences;

    public function __construct()
    {
        $this->evidences = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function getAreaAssignment(): ?AreaAssignment { return $this->areaAssignment; }
    public function setAreaAssignment(?AreaAssignment $areaAssignment): static { $this->areaAssignment = $areaAssignment; return $this; }

    public function getTitle(): ?string { return $this->title; }
    public function setTitle(string $title): static { $this->title = $title; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }

    public function getStartDate(): ?\DateTimeInterface { return $this->startDate; }
    public function setStartDate(\DateTimeInterface $startDate): static { $this->startDate = $startDate; return $this; }

    public function getEndDate(): ?\DateTimeInterface { return $this->endDate; }
    public function setEndDate(\DateTimeInterface $endDate): static { $this->endDate = $endDate; return $this; }

    public function getState(): string { return $this->state; }
    public function setState(string $state): static { $this->state = $state; return $this; }

    public function getTransition(): ?string { return $this->transition; }
    public function setTransition(?string $transition): static { $this->transition = $transition; return $this; }

    public function getIaComments(): ?string { return $this->iaComments; }
    public function setIaComments(?string $iaComments): static { $this->iaComments = $iaComments; return $this; }

    public function getReopenReason(): ?string { return $this->reopenReason; }
    public function setReopenReason(?string $reopenReason): static
    {
        $this->reopenReason = $reopenReason;
        $this->reopenReasonProvided = true;
        return $this;
    }

    public function isReopenReasonProvided(): bool { return $this->reopenReasonProvided; }

    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function setCreatedBy(?User $createdBy): static { $this->createdBy = $createdBy; return $this; }

    public function getEvidences(): Collection { return $this->evidences; }
}
