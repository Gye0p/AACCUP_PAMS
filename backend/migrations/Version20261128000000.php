<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261128000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add framework-specific area definitions and cycle-level Level III area selection metadata';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE program
            ADD program_type VARCHAR(20) NOT NULL DEFAULT 'undergraduate'");
        $this->addSql("UPDATE program SET program_type = 'graduate' WHERE code IN (
            'DEDUM','DEDSciTech','DMMgmt','PHDedMgt','PHDMath','MPH','MAECE','MTE',
            'PHDelt','DEDFil','DEDInstr','MSAgri','MAPsych','MAPE','MBA','PHDMATH2',
            'MSIT','MA','MSMath','MAMathTeach','MAEng','MPM','MPA'
        )");
        $this->addSql("UPDATE program p JOIN college c ON c.id = p.college_id
            SET p.college_id = (SELECT id FROM college WHERE code = 'CTE')
            WHERE c.code = 'GS' AND p.code IN (
                'DEDUM','DEDSciTech','PHDedMgt','MAECE','PHDelt','DEDFil','DEDInstr',
                'MAPE','MA','MAEng'
            )");
        $this->addSql("UPDATE program p JOIN college c ON c.id = p.college_id
            SET p.college_id = (SELECT id FROM college WHERE code = 'CAS')
            WHERE c.code = 'GS' AND p.code IN (
                'PHDMath','MAPsych','PHDMATH2','MSIT','MSMath','MAMathTeach'
            )");
        $this->addSql("UPDATE program p JOIN college c ON c.id = p.college_id
            SET p.college_id = (SELECT id FROM college WHERE code = 'CBA')
            WHERE c.code = 'GS' AND p.code IN ('DMMgmt','MBA','MPM','MPA')");
        $this->addSql("UPDATE program p JOIN college c ON c.id = p.college_id
            SET p.college_id = (SELECT id FROM college WHERE code = 'CNPAHS')
            WHERE c.code = 'GS' AND p.code = 'MPH'");
        $this->addSql("UPDATE program p JOIN college c ON c.id = p.college_id
            SET p.college_id = (SELECT id FROM college WHERE code = 'CAFF')
            WHERE c.code = 'GS' AND p.code = 'MSAgri'");
        $this->addSql("UPDATE program p JOIN college c ON c.id = p.college_id
            SET p.college_id = (SELECT id FROM college WHERE code = 'CIT')
            WHERE c.code = 'GS' AND p.code = 'MTE'");
        $this->addSql("UPDATE users u
            JOIN program p ON p.id = u.program_id
            JOIN college old_college ON old_college.id = u.college_id
            SET u.college_id = p.college_id
            WHERE old_college.code = 'GS'");
        $this->addSql("UPDATE users u JOIN college c ON c.id = u.college_id
            SET u.college_id = NULL
            WHERE c.code = 'GS'");
        $this->addSql("UPDATE users
            SET is_active = 0
            WHERE email IN ('dean.gs@norsu.edu.ph', 'ac.gs@norsu.edu.ph')");
        $this->addSql("DELETE FROM college WHERE code = 'GS'");

        $this->addSql("ALTER TABLE aaccup_area
            ADD framework VARCHAR(50) NOT NULL DEFAULT 'STANDARD_10',
            ADD code VARCHAR(100) NOT NULL DEFAULT '',
            ADD mandatory_for VARCHAR(20) DEFAULT NULL,
            ADD sort_order INT NOT NULL DEFAULT 0");

        $this->addSql("ALTER TABLE accreditation_cycle
            ADD accreditation_phase VARCHAR(20) NOT NULL DEFAULT 'PHASE_1',
            ADD optional_areas_locked TINYINT(1) NOT NULL DEFAULT 0,
            ADD optional_areas_selected_by_id INT DEFAULT NULL,
            ADD optional_areas_selected_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
            ADD phase_one_cycle_id INT DEFAULT NULL");
        $this->addSql('ALTER TABLE accreditation_cycle
            ADD CONSTRAINT FK_CYCLE_OPTIONAL_AREAS_SELECTED_BY
            FOREIGN KEY (optional_areas_selected_by_id) REFERENCES users (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_CYCLE_OPTIONAL_AREAS_SELECTED_BY
            ON accreditation_cycle (optional_areas_selected_by_id)');
        $this->addSql('ALTER TABLE accreditation_cycle
            ADD CONSTRAINT FK_CYCLE_PHASE_ONE_CYCLE
            FOREIGN KEY (phase_one_cycle_id) REFERENCES accreditation_cycle (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_CYCLE_PHASE_ONE_CYCLE
            ON accreditation_cycle (phase_one_cycle_id)');
        $this->addSql('ALTER TABLE internal_accreditor_assignment
            ADD area_assignment_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE internal_accreditor_assignment
            ADD CONSTRAINT FK_IA_ASSIGNMENT_AREA FOREIGN KEY (area_assignment_id) REFERENCES area_assignment (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_IA_ASSIGNMENT_AREA ON internal_accreditor_assignment (area_assignment_id)');
        $this->addSql('DROP INDEX uniq_internal_accreditor_program ON internal_accreditor_assignment');
        $this->addSql('CREATE UNIQUE INDEX uniq_internal_accreditor_area_assignment
            ON internal_accreditor_assignment (internal_accreditor_id, area_assignment_id)');
        $this->addSql("INSERT INTO internal_accreditor_assignment (internal_accreditor_id, program_id, area_assignment_id)
            SELECT ia.internal_accreditor_id, ia.program_id, aa.id
            FROM internal_accreditor_assignment ia
            JOIN area_assignment aa ON aa.cycle_id IN (
                SELECT ac.id FROM accreditation_cycle ac WHERE ac.program_id = ia.program_id
            )
            WHERE ia.area_assignment_id IS NULL");
        $this->addSql('DELETE FROM internal_accreditor_assignment WHERE area_assignment_id IS NULL');

        $this->addSql("UPDATE aaccup_area SET code = CONCAT('STANDARD_', area_number), sort_order =
            CASE area_number
                WHEN 'I' THEN 1 WHEN 'II' THEN 2 WHEN 'III' THEN 3 WHEN 'IV' THEN 4
                WHEN 'V' THEN 5 WHEN 'VI' THEN 6 WHEN 'VII' THEN 7 WHEN 'VIII' THEN 8
                WHEN 'IX' THEN 9 WHEN 'X' THEN 10
                WHEN 'IV-1' THEN 1 WHEN 'IV-2' THEN 2 WHEN 'IV-3' THEN 3
                WHEN 'IV-4' THEN 4 WHEN 'IV-5' THEN 5 ELSE 0 END");
        $this->addSql("UPDATE aaccup_area SET framework = 'LEVEL_IV'
            WHERE area_number IN ('IV-1', 'IV-2', 'IV-3', 'IV-4', 'IV-5')");
        $this->addSql("UPDATE aaccup_area SET code =
            CASE area_number
                WHEN 'IV-1' THEN 'OUTCOME_1'
                WHEN 'IV-2' THEN 'OUTCOME_2'
                WHEN 'IV-3' THEN 'OUTCOME_3'
                WHEN 'IV-4' THEN 'OUTCOME_4'
                WHEN 'IV-5' THEN 'OUTCOME_5'
                ELSE code
            END
            WHERE framework = 'LEVEL_IV'");
        $this->addSql("INSERT INTO aaccup_area (area_number, name, framework, code, mandatory_for, sort_order)
            SELECT 'LICENSURE', 'Licensure Examination', 'LEVEL_III_PHASE2', 'LEVEL3_LICENSURE_EXAMINATION', NULL, 9
            WHERE NOT EXISTS (SELECT 1 FROM aaccup_area WHERE code = 'LEVEL3_LICENSURE_EXAMINATION')");
        $this->addSql("INSERT INTO aaccup_area (area_number, name, framework, code, mandatory_for, sort_order)
            SELECT 'CONSORTIA', 'Consortia and Linkages', 'LEVEL_III_PHASE2', 'LEVEL3_CONSORTIA_LINKAGES', NULL, 10
            WHERE NOT EXISTS (SELECT 1 FROM aaccup_area WHERE code = 'LEVEL3_CONSORTIA_LINKAGES')");
        $this->addSql("UPDATE aaccup_area SET name =
            CASE area_number
                WHEN 'I' THEN 'Vision, Mission, Goals and Objectives'
                WHEN 'III' THEN 'Curriculum and Instruction'
                WHEN 'IV' THEN 'Students'
                WHEN 'VI' THEN 'Extension and Community Involvement'
                WHEN 'VII' THEN 'Library'
                WHEN 'VIII' THEN 'Physical Facilities'
                WHEN 'IV-1' THEN 'Research and Scholarly Publications'
                WHEN 'IV-2' THEN 'Teaching and Learning, Performance of Graduates'
                WHEN 'IV-3' THEN 'Community Service'
                WHEN 'IV-4' THEN 'International Linkages and Consortia'
                WHEN 'IV-5' THEN 'Well-developed Planning Process (Quality Assurance Mechanisms)'
                ELSE name
            END");
    }

    public function down(Schema $schema): void
    {
        // Rollback limitation: this down() migration recreates only a placeholder
        // GS college and cannot restore its former program or user assignments.
        // Restore the pre-migration database backup for a complete rollback.
        $this->addSql("INSERT INTO internal_accreditor_assignment (internal_accreditor_id, program_id)
            SELECT DISTINCT ia.internal_accreditor_id, ia.program_id
            FROM internal_accreditor_assignment ia
            WHERE ia.area_assignment_id IS NOT NULL");
        $this->addSql("DELETE FROM internal_accreditor_assignment WHERE area_assignment_id IS NOT NULL");
        $this->addSql('DROP INDEX uniq_internal_accreditor_area_assignment ON internal_accreditor_assignment');
        $this->addSql('ALTER TABLE internal_accreditor_assignment
            DROP FOREIGN KEY FK_IA_ASSIGNMENT_AREA');
        $this->addSql('DROP INDEX IDX_IA_ASSIGNMENT_AREA ON internal_accreditor_assignment');
        $this->addSql('ALTER TABLE internal_accreditor_assignment DROP area_assignment_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_internal_accreditor_program
            ON internal_accreditor_assignment (program_id)');
        $this->addSql("INSERT INTO college (name, code)
            SELECT 'Graduate School', 'GS'
            WHERE NOT EXISTS (SELECT 1 FROM college WHERE code = 'GS')");
        $this->addSql('ALTER TABLE accreditation_cycle DROP FOREIGN KEY FK_CYCLE_PHASE_ONE_CYCLE');
        $this->addSql('DROP INDEX IDX_CYCLE_PHASE_ONE_CYCLE ON accreditation_cycle');
        $this->addSql('ALTER TABLE accreditation_cycle DROP FOREIGN KEY FK_CYCLE_OPTIONAL_AREAS_SELECTED_BY');
        $this->addSql('DROP INDEX IDX_CYCLE_OPTIONAL_AREAS_SELECTED_BY ON accreditation_cycle');
        $this->addSql('ALTER TABLE accreditation_cycle
            DROP accreditation_phase,
            DROP optional_areas_locked,
            DROP optional_areas_selected_by_id,
            DROP optional_areas_selected_at,
            DROP phase_one_cycle_id');
        $this->addSql("DELETE FROM aaccup_area WHERE area_number IN ('LICENSURE', 'CONSORTIA')");
        $this->addSql('ALTER TABLE aaccup_area
            DROP framework,
            DROP code,
            DROP mandatory_for,
            DROP sort_order');
        $this->addSql('ALTER TABLE program DROP program_type');
    }
}
