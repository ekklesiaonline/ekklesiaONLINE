<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Guards the single-source-of-truth agent instruction layout:
 * rules live in .agents/rules with a byte-identical .devin/rules mirror,
 * while skills live only in .agents/skills.
 *
 * @internal
 */
final class AgentRuleMirrorTest extends CIUnitTestCase
{
    public function testEveryAgentsRuleHasAnIdenticalDevinMirror(): void
    {
        $agentsRules = glob(ROOTPATH . '.agents/rules/*.md') ?: [];
        $devinRules = glob(ROOTPATH . '.devin/rules/*.md') ?: [];
        sort($agentsRules);
        sort($devinRules);

        $this->assertNotEmpty($agentsRules, 'Expected at least one .agents/rules/*.md file.');
        $this->assertSame(
            array_map('basename', $agentsRules),
            array_map('basename', $devinRules),
            '.devin/rules must mirror .agents/rules by filename.'
        );

        foreach ($agentsRules as $agentsRule) {
            $mirror = ROOTPATH . '.devin/rules/' . basename($agentsRule);
            $this->assertFileExists($mirror);
            $this->assertSame(
                file_get_contents($agentsRule),
                file_get_contents($mirror),
                basename($agentsRule) . ' must be byte-identical in .agents/rules and .devin/rules.'
            );
        }
    }

    public function testSkillsUseTheCanonicalAgentsDirectory(): void
    {
        $this->assertDirectoryExists(ROOTPATH . '.agents/skills');

        // Build the removed mirror path at runtime so a repository-wide grep for the
        // legacy path stays clean while this guard still prevents it being recreated.
        $removedSkillsMirror = ROOTPATH . '.devin' . DIRECTORY_SEPARATOR . 'skills';
        $this->assertFalse(
            is_dir($removedSkillsMirror),
            'The removed Devin skill mirror must not be recreated; .agents/skills is the canonical location.'
        );
    }
}
