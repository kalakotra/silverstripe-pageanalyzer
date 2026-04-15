<?php

declare(strict_types=1);

namespace Kalakotra\PageAnalyzer\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Forms\FieldList;

/**
 * Extends SiteTree to inject AI action buttons into the CMS toolbar.
 *
 * All action handlers live on PageAnalyzerExtension (the DataObject extension).
 * lekoala/silverstripe-cms-actions routes CustomAction clicks to DataObject methods
 * via AJAX, so no controller-level handlers are needed here.
 *
 * Buttons added:
 *  - "Analyse with AI"        → calls PageAnalyzerExtension::doAnalyseWithAI()
 *  - "Apply All AI Changes"   → calls PageAnalyzerExtension::doApplyAllAIChanges()
 *    (shown only when HasAIRecommendation is true)
 *
 * Apply via YAML:
 * ```yaml
 * SilverStripe\CMS\Model\SiteTree:
 *   extensions:
 *     - Kalakotra\PageAnalyzer\Extensions\PageAnalyzerCMSExtension
 * ```
 */
class PageAnalyzerCMSExtension extends Extension
{
    private const CUSTOM_ACTION_CLASS = 'LeKoala\\CmsActions\\CustomAction';

    // No allowed_actions needed — all handlers are on the DataObject extension.

    // =========================================================================
    // updateCMSActions — inject buttons into CMS toolbar
    // =========================================================================

    public function updateCMSActions(FieldList $actions): void
    {
        /** @var SiteTree $page */
        $page = $this->owner;
        if (!$page->hasExtension(PageAnalyzerExtension::class)) {
            return;
        }

        if (!class_exists(self::CUSTOM_ACTION_CLASS)) {
            return;
        }

        $majorActions = $actions->fieldByName('MajorActions') ?? $actions;

        // ── Primary: "Analyse with AI" ────────────────────────────────────────
        // CustomAction routes the click to PageAnalyzerExtension::doAnalyseWithAI()
        // on the page DataObject via AJAX. setShouldRefresh() reloads the CMS
        // after the action completes so the AI Analysis tab shows new data.
        $customActionClass = self::CUSTOM_ACTION_CLASS;
        $analyseAction = $customActionClass::create('doAnalyseWithAI', 'Analyse with AI')
            ->setShouldRefresh(true)
            ->setRedirectURL('/admin/pages/edit/show/' . $page->ID)
            ->addExtraClass('btn-primary')
            ->setDescription('Generates SEO recommendations using the active AI provider.');

        $majorActions->push($analyseAction);

        // ── Secondary: apply buttons — only when recommendations exist ─────────
        /*if ($page->HasAIRecommendation) {
            $majorActions->push(
                CustomAction::create('doApplyAllAIChanges', 'Apply All AI Changes')
                    ->setShouldRefresh(true)
                    ->addExtraClass('btn btn-success pageanalyzer-apply-all-btn')
                    ->setDescription('Applies Meta Title, Meta Description and Content from AI recommendations.')
            );
        }*/
    }

    
}
