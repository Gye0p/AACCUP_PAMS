<?php

namespace App\Tests\State;

use App\Entity\AccreditationCycle;
use App\State\AccreditationCycleProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class AccreditationCycleProcessorTest extends TestCase
{
    public function testUndergraduateLevelThreeUsesInstructionAndExtension(): void
    {
        self::assertSame(['III', 'VI'], AccreditationCycleProcessor::mandatoryAreaNumbers('undergraduate'));
    }

    public function testGraduateLevelThreeUsesInstructionAndResearch(): void
    {
        self::assertSame(['III', 'V'], AccreditationCycleProcessor::mandatoryAreaNumbers('graduate'));
    }

    public function testStandardCycleUsesTenStandardAreas(): void
    {
        self::assertSame(
            ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X'],
            AccreditationCycleProcessor::standardAreaNumbers()
        );
    }

    public function testLevelFourUsesFiveOutcomeAreas(): void
    {
        self::assertSame(
            ['IV-1', 'IV-2', 'IV-3', 'IV-4', 'IV-5'],
            AccreditationCycleProcessor::levelFourOutcomeAreaNumbers()
        );
    }

    public function testUndergraduateLevelThreeAcceptsAllowedOptionalAreas(): void
    {
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V', 'STANDARD_VII'],
            'undergraduate'
        );
        self::assertTrue(true);
    }

    public function testGraduateLevelThreeAcceptsAllowedOptionalAreas(): void
    {
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_VI', 'LEVEL3_CONSORTIA_LINKAGES'],
            'graduate'
        );
        self::assertTrue(true);
    }

    public function testLevelThreeRejectsDuplicateOptionalAreas(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V', 'STANDARD_V'],
            'undergraduate'
        );
    }

    public function testLevelThreeRejectsOneOptionalArea(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V'],
            'undergraduate'
        );
    }

    public function testUndergraduateLevelThreeRejectsMandatoryAreaOverlap(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_VI', 'STANDARD_VII'],
            'undergraduate'
        );
    }

    public function testGraduateLevelThreeRejectsMandatoryAreaOverlap(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::validateLevelThreeOptionalAreaCodes(
            ['STANDARD_V', 'STANDARD_VII'],
            'graduate'
        );
    }

    public function testLockedOptionalAreaSelectionRejectsProgramHeadEdit(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::assertOptionalAreaSelectionEditable(true, true, false);
    }

    public function testLockedOptionalAreaSelectionAllowsAdminEdit(): void
    {
        AccreditationCycleProcessor::assertOptionalAreaSelectionEditable(true, true, true);
        self::assertTrue(true);
    }

    public function testLockedOptionalAreaSelectionRejectsUnauthenticatedEdit(): void
    {
        $this->expectException(UnprocessableEntityHttpException::class);
        AccreditationCycleProcessor::assertOptionalAreaSelectionEditable(true, false, false);
    }

    public function testPhaseTwoCycleCanReferencePhaseOneCycleForSarRecommendations(): void
    {
        $phaseOne = new AccreditationCycle();
        $phaseTwo = new AccreditationCycle();
        $phaseTwo->setPhaseOneCycle($phaseOne);

        self::assertSame($phaseOne, $phaseTwo->getSarSourceCycle());
    }

    public function testCycleWithoutPhaseOneLinkUsesItsOwnSarRecommendations(): void
    {
        $cycle = new AccreditationCycle();
        self::assertSame($cycle, $cycle->getSarSourceCycle());
    }
}
