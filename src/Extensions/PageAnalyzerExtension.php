<?php

declare(strict_types=1);

namespace Kalakotra\PageAnalyzer\Extensions;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TextField;
use Kalakotra\AIGateway\Exceptions\AIProviderException;
use Kalakotra\PageAnalyzer\Exceptions\PageAnalysisException;
use Kalakotra\PageAnalyzer\Services\PageAnalysisService;

/**
 * Extends SiteTree with AI analysis fields, CMS UI, and action handlers.
 *
 * CMS fields:
 *  - FocusKeywords field in the SEO tab
 *  - "AI Analysis" tab with current vs AI-recommended comparison (read-only)
 *
 * Action methods (called by lekoala/silverstripe-cms-actions CustomAction buttons
 * defined in PageAnalyzerCMSExtension::updateCMSActions):
 *  doAnalyseWithAI()      — runs PageAnalysisService and persists recommendations
 *  doApplyAllAIChanges()  — copies all three AI fields to live fields
 *
 * Apply to Page via YAML:
 * ```yaml
 * SilverStripe\CMS\Model\SiteTree:
 *   extensions:
 *     - Kalakotra\PageAnalyzer\Extensions\PageAnalyzerExtension
 * ```
 */
class PageAnalyzerExtension extends Extension
{
    // =========================================================================
    // DB fields
    // =========================================================================

    private static array $db = [
        // Focus keywords that drive the AI prompt
        'FocusKeywords' => 'Varchar(255)',

        // AI analysis output
        'AIRecommendedContent'         => 'HTMLText',
        'AIRecommendedMetaTitle'       => 'Varchar(255)',
        'AIRecommendedMetaDescription' => 'Text',

        // State flags
        'HasAIRecommendation' => 'Boolean',
        'LastAnalysedAt'      => 'Datetime',
        'AnalysisModelUsed'   => 'Varchar(128)',
    ];

    // =========================================================================
    // CMS Fields
    // =========================================================================

    public function updateCMSFields(FieldList $fields): void
    {
        // ── Focus Keywords (added to existing SEO/Metadata tab if present)
        $fields->addFieldToTab(
            'Root.SEO',
            TextField::create('FocusKeywords', 'Focus Keywords')
                ->setDescription('Comma-separated keywords used to drive the AI analysis prompt.'),
        );

        // ── AI Analysis tab
        $fields->findOrMakeTab('Root.AIAnalysis', 'AI Analysis');

        // Indicator banner — shown when recommendations are pending
        if ($this->owner->HasAIRecommendation) {
            $fields->addFieldToTab('Root.AIAnalysis', LiteralField::create(
                'AIRecommendationIndicator',
                $this->buildIndicatorBanner(),
            ));
        }

        // Last analysis metadata
        if ($this->owner->LastAnalysedAt) {
            $fields->addFieldToTab('Root.AIAnalysis', LiteralField::create(
                'AnalysisMeta',
                sprintf(
                    '<p class="pageanalyzer-meta">Last analysed: <strong>%s</strong> using model <code>%s</code></p>',
                    $this->owner->obj('LastAnalysedAt')->Nice(),
                    htmlspecialchars((string) $this->owner->AnalysisModelUsed),
                ),
            ));
        } else {
            $fields->addFieldToTab('Root.AIAnalysis', LiteralField::create(
                'AnalysisMeta',
                '<p class="pageanalyzer-meta">No analysis run yet. '
                . 'Click <strong>🤖 Analyse with AI</strong> in the toolbar above to generate recommendations.</p>',
            ));
        }

        // ── SEO Meta comparison section
        $fields->addFieldToTab('Root.AIAnalysis', LiteralField::create(
            'SeoSectionHeader',
            '<h4 class="pageanalyzer-section-title">SEO Meta Recommendations</h4>',
        ));

        $fields->addFieldToTab('Root.AIAnalysis', LiteralField::create(
            'MetaComparisonTable',
            $this->buildMetaComparisonTable(),
        ));

        // ── AI Recommended Content section
        $fields->addFieldToTab('Root.AIAnalysis', LiteralField::create(
            'ContentSectionHeader',
            '<h4 class="pageanalyzer-section-title">Optimised Content</h4>',
        ));

        $fields->addFieldToTab('Root.AIAnalysis', LiteralField::create(
            'ContentComparison',
            $this->buildContentComparison(),
        ));

        // Hidden readonly field — lets SS form binding read HasAIRecommendation
        $fields->addFieldsToTab('Root.AIAnalysis', [
            ReadonlyField::create('HasAIRecommendation', '')->setTitle(''),
        ]);
    }

    // =========================================================================
    // Action handlers — called by CustomAction buttons via lekoala/cms-actions
    // =========================================================================

    /**
     * Run AI analysis on this page and persist the recommendations.
     *
     * Called via CustomAction('doAnalyseWithAI') defined in PageAnalyzerCMSExtension.
     * Returning a string causes the module to display it as a success notification.
     * Throwing an exception causes the module to display it as an error notification.
     */
    public function doAnalyseWithAI($_data, $_form): string
    {
        try {
            /** @var PageAnalysisService $service */
            $service = Injector::inst()->get(PageAnalysisService::class);
            $service->analyse($this->owner);

            return '✅ Analysis complete. AI recommendations are available in the "AI Analysis" tab.';

        } catch (AIProviderException $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                '[PageAnalyzer] Gateway error',
                ['message' => $e->getMessage(), 'http_status' => $e->getHttpStatusCode()]
            );

            throw new \RuntimeException('AI Gateway error: ' . $e->getMessage(), 0, $e);

        } catch (PageAnalysisException $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                '[PageAnalyzer] Analysis error',
                ['message' => $e->getMessage(), 'reason' => $e->getReason()]
            );

            throw new \RuntimeException(
                'Analysis error (' . $e->getReason() . '): ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Apply all three AI recommendations to the page's live fields.
     *
     * Called via CustomAction('doApplyAllAIChanges') defined in PageAnalyzerCMSExtension.
     */
    public function doApplyAllAIChanges($_data, $_form): string
    {
        $page = $this->owner;

        if (!$page->HasAIRecommendation) {
            throw new \RuntimeException('No AI recommendations available. Run the analysis first.');
        }

        $page->MetaTitle       = $page->AIRecommendedMetaTitle;
        $page->MetaDescription = $page->AIRecommendedMetaDescription;
        $page->Content         = $page->AIRecommendedContent;

        // Clear the flag — all recommendations have been applied
        $page->HasAIRecommendation = false;

        // Full write: creates a new version so the editor can review diff in history
        $page->write();

        return '✅ All AI recommendations applied (Meta Title, Meta Description, Content). Page saved as new draft.';
    }

    // =========================================================================
    // Virtual fields
    // =========================================================================

    /**
     * Sidebar label rendered by SiteTree's right-hand panel hook.
     */
    public function getAIStatusLabel(): DBHTMLText
    {
        $html = $this->owner->HasAIRecommendation
            ? '<span class="pageanalyzer-sidebar-badge pageanalyzer-sidebar-badge--pending">'
              . '💡 AI has suggestions for SEO'
              . '</span>'
            : '<span class="pageanalyzer-sidebar-badge pageanalyzer-sidebar-badge--none">'
              . 'No AI suggestions'
              . '</span>';

        return DBHTMLText::create()->setValue($html);
    }

    // =========================================================================
    // Private UI builders
    // =========================================================================

    private function buildIndicatorBanner(): string
    {
        return '<div class="pageanalyzer-indicator-banner">'
            . '<strong>💡 AI has suggestions for SEO improvements.</strong> '
            . 'Review the recommendations below. Use <strong>✅ Apply All AI Changes</strong> '
            . 'in the toolbar to apply them.'
            . '</div>';
    }

    /**
     * Side-by-side table: current vs AI-recommended meta values (read-only).
     * Apply operations are handled by toolbar CustomAction buttons.
     */
    private function buildMetaComparisonTable(): string
    {
        $currentTitle        = htmlspecialchars((string) $this->owner->MetaTitle);
        $currentDesc         = htmlspecialchars((string) $this->owner->MetaDescription);
        $recommendedTitle    = htmlspecialchars((string) $this->owner->AIRecommendedMetaTitle);
        $recommendedDesc     = htmlspecialchars((string) $this->owner->AIRecommendedMetaDescription);

        $currentTitleLen     = mb_strlen((string) $this->owner->MetaTitle);
        $currentDescLen      = mb_strlen((string) $this->owner->MetaDescription);
        $recommendedTitleLen = mb_strlen((string) $this->owner->AIRecommendedMetaTitle);
        $recommendedDescLen  = mb_strlen((string) $this->owner->AIRecommendedMetaDescription);

        $noRecommendation = !$this->owner->HasAIRecommendation;
        $emptyMsg         = '<em class="pageanalyzer-empty">No recommendation — click 🤖 Analyse with AI in the toolbar.</em>';

        return <<<HTML
        <div class="pageanalyzer-comparison-wrap">
          <table class="pageanalyzer-comparison-table">
            <thead>
              <tr>
                <th class="col-label">Field</th>
                <th class="col-current">Current Value</th>
                <th class="col-ai">AI Recommendation</th>
              </tr>
            </thead>
            <tbody>

              <!-- Meta Title row -->
              <tr>
                <td class="col-label"><strong>Meta Title</strong><br><small>Max 60 characters</small></td>
                <td class="col-current">
                  <div class="pageanalyzer-value">{$currentTitle}</div>
                  {$this->charBadge($currentTitleLen, 60)}
                </td>
                <td class="col-ai">
                  {$this->renderAIValue($recommendedTitle, $recommendedTitleLen, 60, $noRecommendation, $emptyMsg)}
                </td>
              </tr>

              <!-- Meta Description row -->
              <tr>
                <td class="col-label"><strong>Meta Description</strong><br><small>Max 160 characters</small></td>
                <td class="col-current">
                  <div class="pageanalyzer-value">{$currentDesc}</div>
                  {$this->charBadge($currentDescLen, 160)}
                </td>
                <td class="col-ai">
                  {$this->renderAIValue($recommendedDesc, $recommendedDescLen, 160, $noRecommendation, $emptyMsg)}
                </td>
              </tr>

            </tbody>
          </table>
        </div>
        HTML;
    }

    /**
     * Side-by-side content comparison (read-only).
     */
    private function buildContentComparison(): string
    {
        $hasRecommendation = (bool) $this->owner->HasAIRecommendation;

        $currentContent = $this->owner->obj('Content')->forTemplate()
            ?? '<em class="pageanalyzer-empty">No content.</em>';

        $aiContent = $hasRecommendation
            ? ($this->owner->obj('AIRecommendedContent')->forTemplate()
                ?? '<em class="pageanalyzer-empty">Empty response.</em>')
            : '<em class="pageanalyzer-empty">No recommendation — click 🤖 Analyse with AI in the toolbar.</em>';

        return <<<HTML
        <div class="pageanalyzer-comparison-wrap pageanalyzer-comparison-wrap--content">
          <div class="pageanalyzer-content-cols">
            <div class="pageanalyzer-content-col">
              <div class="pageanalyzer-content-col-header">Current Content</div>
              <div class="pageanalyzer-content-preview">{$currentContent}</div>
            </div>
            <div class="pageanalyzer-content-col pageanalyzer-content-col--ai">
              <div class="pageanalyzer-content-col-header">AI Recommendation</div>
              <div class="pageanalyzer-content-preview">{$aiContent}</div>
            </div>
          </div>
        </div>
        HTML;
    }

    /**
     * Render the AI recommended value cell with char badge.
     */
    private function renderAIValue(
        string $value,
        int $length,
        int $limit,
        bool $noRecommendation,
        string $emptyMsg,
    ): string {
        if ($noRecommendation || $value === '') {
            return $emptyMsg;
        }

        return '<div class="pageanalyzer-value pageanalyzer-value--ai">' . $value . '</div>'
            . $this->charBadge($length, $limit);
    }

    /**
     * Render an inline character count badge.
     */
    private function charBadge(int $length, int $limit): string
    {
        if ($length === 0) {
            return '<span class="pageanalyzer-char-badge pageanalyzer-char-badge--empty">0 / ' . $limit . '</span>';
        }

        $pct = $length / $limit;

        $modifier = match (true) {
            $length > $limit => 'over',
            $pct >= 0.9      => 'warn',
            default          => 'ok',
        };

        $icon = match ($modifier) {
            'over'  => '⚠️',
            'warn'  => '🟡',
            default => '✅',
        };

        return sprintf(
            '<span class="pageanalyzer-char-badge pageanalyzer-char-badge--%s">%s %d / %d characters</span>',
            $modifier,
            $icon,
            $length,
            $limit,
        );
    }
}
