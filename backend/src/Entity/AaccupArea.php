<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Repository\AaccupAreaRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: AaccupAreaRepository::class)]
#[ApiResource(
    operations: [
        new GetCollection(),
        new Get(),
    ],
    normalizationContext: ['groups' => ['area:read']],
)]
class AaccupArea
{
    public const FRAMEWORK_STANDARD_10 = 'STANDARD_10';
    public const FRAMEWORK_LEVEL_III_PHASE2 = 'LEVEL_III_PHASE2';
    public const FRAMEWORK_LEVEL_IV = 'LEVEL_IV';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['area:read', 'assignment:read', 'activity:read', 'ia_assignment:read', 'cycle:read'])]
    private ?int $id = null;

    /** Roman numeral area number: I through X */
    #[ORM\Column(length: 10)]
    #[Assert\NotBlank]
    #[Groups(['area:read', 'assignment:read', 'activity:read', 'ia_assignment:read', 'cycle:read'])]
    private ?string $areaNumber = null;

    #[ORM\Column(length: 50)]
    #[Assert\NotBlank]
    #[Groups(['area:read', 'assignment:read', 'activity:read', 'ia_assignment:read', 'cycle:read'])]
    private string $framework = self::FRAMEWORK_STANDARD_10;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Groups(['area:read', 'assignment:read', 'activity:read', 'ia_assignment:read', 'cycle:read'])]
    private string $code = '';

    #[ORM\Column(length: 20, nullable: true)]
    #[Groups(['area:read', 'assignment:read', 'activity:read', 'cycle:read'])]
    private ?string $mandatoryFor = null;

    #[ORM\Column]
    #[Groups(['area:read', 'assignment:read', 'activity:read', 'cycle:read'])]
    private int $sortOrder = 0;

    #[ORM\Column(length: 200)]
    #[Assert\NotBlank]
    #[Groups(['area:read', 'assignment:read', 'activity:read', 'ia_assignment:read', 'cycle:read'])]
    private ?string $name = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['area:read'])]
    private ?string $description = null;

    public function getId(): ?int { return $this->id; }

    public function getAreaNumber(): ?string { return $this->areaNumber; }
    public function setAreaNumber(string $areaNumber): static { $this->areaNumber = $areaNumber; return $this; }

    public function getFramework(): string { return $this->framework; }
    public function setFramework(string $framework): static { $this->framework = $framework; return $this; }

    public function getCode(): string { return $this->code; }
    public function setCode(string $code): static { $this->code = $code; return $this; }

    public function getMandatoryFor(): ?string { return $this->mandatoryFor; }
    public function setMandatoryFor(?string $mandatoryFor): static { $this->mandatoryFor = $mandatoryFor; return $this; }

    public function getSortOrder(): int { return $this->sortOrder; }
    public function setSortOrder(int $sortOrder): static { $this->sortOrder = $sortOrder; return $this; }

    #[Groups(['area:read', 'assignment:read', 'activity:read', 'ia_assignment:read', 'cycle:read'])]
    public function getDisplayLabel(): string
    {
        if ($this->framework === self::FRAMEWORK_LEVEL_IV) {
            return 'Outcome Area ' . str_replace('IV-', '', $this->areaNumber ?? '');
        }
        if (in_array($this->code, ['LEVEL3_LICENSURE_EXAMINATION', 'LEVEL3_CONSORTIA_LINKAGES'], true)) {
            return $this->name ?? '';
        }
        return 'Area ' . ($this->areaNumber ?? '');
    }

    public function getName(): ?string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }
}
