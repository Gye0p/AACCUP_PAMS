<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Patch;
use App\Repository\AccreditationCycleRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: AccreditationCycleRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
        new Post(security: "is_granted('ROLE_QUAMC_ADMIN')"),
        new Patch(security: "is_granted('ROLE_QUAMC_ADMIN') or is_granted('ROLE_PROGRAM_HEAD')"),
    ],
    normalizationContext: ['groups' => ['cycle:read']],
    denormalizationContext: ['groups' => ['cycle:write']],
)]
class AccreditationCycle
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PENDING = 'pending';
    public const PHASE_1 = 'PHASE_1';
    public const PHASE_2 = 'PHASE_2';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['cycle:read', 'activity:read', 'assignment:read'])]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Program::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    #[Groups(['cycle:read', 'cycle:write', 'assignment:read'])]
    private ?Program $program = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Groups(['cycle:read', 'cycle:write', 'activity:read', 'assignment:read'])]
    private ?string $academicYear = null;

    /** Date NORSU received the SAR from AACCUP — used to compute compliance_deadline */
    #[ORM\Column(type: 'date')]
    #[Assert\NotNull]
    #[Groups(['cycle:read', 'cycle:write'])]
    private ?\DateTimeInterface $sarReceivedDate = null;

    /** Locked at sarReceivedDate + 1 year. Never changeable. */
    #[ORM\Column(type: 'date')]
    #[Groups(['cycle:read'])]
    private ?\DateTimeInterface $complianceDeadline = null;

    #[ORM\Column(length: 20)]
    #[Groups(['cycle:read'])]
    private string $status = self::STATUS_ACTIVE;

    #[ORM\Column(length: 20)]
    #[Assert\NotBlank]
    #[Groups(['cycle:read', 'cycle:write'])]
    private ?string $accreditationLevel = null;

    /** undergraduate or graduate; used only for Level III cycles */
    #[ORM\Column(length: 20, nullable: true)]
    #[Groups(['cycle:read', 'cycle:write'])]
    private ?string $programType = null;

    #[ORM\Column(length: 20)]
    #[Groups(['cycle:read'])]
    private string $accreditationPhase = self::PHASE_1;

    #[ORM\Column]
    #[Groups(['cycle:read'])]
    private bool $optionalAreasLocked = false;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Groups(['cycle:read'])]
    private ?User $optionalAreasSelectedBy = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['cycle:read'])]
    private ?\DateTimeImmutable $optionalAreasSelectedAt = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[Groups(['cycle:read', 'cycle:write'])]
    private ?AccreditationCycle $phaseOneCycle = null;

    #[ORM\OneToMany(targetEntity: AreaAssignment::class, mappedBy: 'cycle', cascade: ['persist'])]
    #[Groups(['cycle:read'])]
    private Collection $areaAssignments;

    /** JSON array of optional AACCUP area IDs chosen by Program Head (Level III programs pick 2 optional areas) */
    #[ORM\Column(type: 'json', nullable: true)]
    #[Groups(['cycle:read', 'cycle:write'])]
    private ?array $optionalAreaIds = null;

    private bool $optionalAreaIdsProvided = false;

    /** Transient reason supplied when QUAMC Admin records or changes optional areas on the program's behalf */
    #[Groups(['cycle:write'])]
    private ?string $optionalAreasChangeReason = null;

    private bool $optionalAreasChangeReasonProvided = false;

    public function __construct()
    {
        $this->areaAssignments = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function getProgram(): ?Program { return $this->program; }
    public function setProgram(?Program $program): static { $this->program = $program; return $this; }

    public function getAcademicYear(): ?string { return $this->academicYear; }
    public function setAcademicYear(string $academicYear): static { $this->academicYear = $academicYear; return $this; }

    public function getSarReceivedDate(): ?\DateTimeInterface { return $this->sarReceivedDate; }
    public function setSarReceivedDate(\DateTimeInterface $sarReceivedDate): static
    {
        $this->sarReceivedDate = $sarReceivedDate;
        // Auto-compute compliance deadline: SAR date + 1 year (locked forever)
        $this->complianceDeadline = \DateTimeImmutable::createFromInterface($sarReceivedDate)
            ->modify('+1 year');
        return $this;
    }

    public function getComplianceDeadline(): ?\DateTimeInterface { return $this->complianceDeadline; }

    public function getStatus(): string { return $this->status; }
    public function setStatus(string $status): static { $this->status = $status; return $this; }

    public function getAccreditationLevel(): ?string { return $this->accreditationLevel; }
    public function setAccreditationLevel(string $accreditationLevel): static { $this->accreditationLevel = $accreditationLevel; return $this; }

    public function getProgramType(): ?string { return $this->programType; }
    public function setProgramType(?string $programType): static { $this->programType = $programType; return $this; }

    public function getAccreditationPhase(): string { return $this->accreditationPhase; }
    public function setAccreditationPhase(string $accreditationPhase): static { $this->accreditationPhase = $accreditationPhase; return $this; }

    public function isOptionalAreasLocked(): bool { return $this->optionalAreasLocked; }
    public function setOptionalAreasLocked(bool $optionalAreasLocked): static { $this->optionalAreasLocked = $optionalAreasLocked; return $this; }

    public function getOptionalAreasSelectedBy(): ?User { return $this->optionalAreasSelectedBy; }
    public function setOptionalAreasSelectedBy(?User $optionalAreasSelectedBy): static { $this->optionalAreasSelectedBy = $optionalAreasSelectedBy; return $this; }

    public function getOptionalAreasSelectedAt(): ?\DateTimeImmutable { return $this->optionalAreasSelectedAt; }
    public function setOptionalAreasSelectedAt(?\DateTimeImmutable $optionalAreasSelectedAt): static { $this->optionalAreasSelectedAt = $optionalAreasSelectedAt; return $this; }

    public function getPhaseOneCycle(): ?AccreditationCycle { return $this->phaseOneCycle; }
    public function setPhaseOneCycle(?AccreditationCycle $phaseOneCycle): static { $this->phaseOneCycle = $phaseOneCycle; return $this; }

    public function getSarSourceCycle(): AccreditationCycle
    {
        return $this->phaseOneCycle ?? $this;
    }

    public function getAreaAssignments(): Collection { return $this->areaAssignments; }
    public function addAreaAssignment(AreaAssignment $aa): static
    {
        if (!$this->areaAssignments->contains($aa)) {
            $this->areaAssignments->add($aa);
            $aa->setCycle($this);
        }
        return $this;
    }

    public function getOptionalAreaIds(): ?array { return $this->optionalAreaIds; }
    public function setOptionalAreaIds(?array $optionalAreaIds): static
    {
        $this->optionalAreaIds = $optionalAreaIds !== null
            ? array_values(array_map(static fn ($id) => is_numeric($id) ? (int) $id : $id, $optionalAreaIds))
            : null;
        $this->optionalAreaIdsProvided = true;
        return $this;
    }

    public function isOptionalAreaIdsProvided(): bool { return $this->optionalAreaIdsProvided; }

    public function getOptionalAreasChangeReason(): ?string { return $this->optionalAreasChangeReason; }
    public function setOptionalAreasChangeReason(?string $optionalAreasChangeReason): static
    {
        $this->optionalAreasChangeReason = $optionalAreasChangeReason;
        $this->optionalAreasChangeReasonProvided = true;
        return $this;
    }

    public function isOptionalAreasChangeReasonProvided(): bool { return $this->optionalAreasChangeReasonProvided; }
}
