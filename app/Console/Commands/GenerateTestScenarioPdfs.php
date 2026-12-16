<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

#[Signature('app:generate-test-scenario-pdfs')]
#[Description('Generate PDF test scenarios for ClaimAiTest and LiveSearchTest')]
class GenerateTestScenarioPdfs extends Command
{
    public function handle()
    {
        $this->info('Generating test scenario PDFs...');

        $this->generateClaimAiPdf();
        $this->generateLiveSearchPdf();

        $this->info('Done.');
    }

    private function generateClaimAiPdf()
    {
        $data = [
            'title' => 'ClaimAiTest Scenarios',
            'scenarios' => [
                [
                    'name' => 'AI Triage Persists Advisory Result and Audit Log',
                    'description' => 'Verifies that AI triage correctly calls the NVIDIA API, persists the triage category and suggestion, logs the event to the audit trail, and renders the result in the claims dashboard.',
                ],
                [
                    'name' => 'AI Research Persists Cited Results and Audit Log',
                    'description' => 'Verifies that AI research correctly calls the NVIDIA API, persists the research citations, logs the event to the audit trail, and ensures the researchers details are stored.',
                ],
                [
                    'name' => 'AI Triage Suggests Gathering More Evidence When Attributable but Evidence Is Weak',
                    'description' => 'Verifies that when the decider rates the cause airline-attributable (>= 0.7) but evidence strength is below 2.0, the persisted suggestion is to pursue while gathering more evidence first.',
                ],
                [
                    'name' => 'AI Triage Suggests Likely Extraordinary When Not Airline Attributable',
                    'description' => 'Verifies that when the decider rates airline attribution below 0.4 (e.g. weather), the persisted category and the likely-extraordinary-circumstances suggestion are stored for human review.',
                ],
                [
                    'name' => 'AI Triage Persists Decider Error Without Category or Suggestion',
                    'description' => 'Verifies that an HTTP 500 from the Perplexity Decider is persisted as an error with no category or suggestion, while the triage timestamp and audit-log entry are still recorded.',
                ],
                [
                    'name' => 'Safety Guard Blocks AI Triage Before Decider Is Called',
                    'description' => 'Verifies that an unsafe Safety Guard verdict blocks triage: no request is sent to the decider endpoint, and the block reason, timestamp and audit-log entry are persisted instead of a category or suggestion.',
                ],
                [
                    'name' => 'Findings Report Summarises Both Airports and Triage',
                    'description' => 'Verifies that the structured findings report at the top of AI Assistants summarises the EoC events linked for BOTH departure and arrival airports, the Perplexity category/attribution/evidence scores, and the checker recommendation — composed from stored results with no extra AI call.',
                ],
            ],
        ];

        $pdf = Pdf::loadView('reports.test_scenarios', $data);
        Storage::disk('public')->put('test-scenarios/ClaimAiTest.pdf', $pdf->output());
        $this->info('Generated: storage/app/public/test-scenarios/ClaimAiTest.pdf');
    }

    private function generateLiveSearchPdf()
    {
        $data = [
            'title' => 'LiveSearchTest Scenarios',
            'scenarios' => [
                ['name' => 'Merges engines and analyses scope', 'description' => 'Checks that multiple search engines are aggregated and scoped correctly.'],
                ['name' => 'Local news ground stop article kept for IAD', 'description' => 'Ensures relevant local news is prioritized for specific airports.'],
                ['name' => 'Accepts european date format', 'description' => 'Validates DD/MM/YYYY date input parsing.'],
                ['name' => 'Rejects invalid european date', 'description' => 'Ensures invalid date formats return appropriate feedback.'],
                ['name' => 'Form shows without airport', 'description' => 'Verifies UI availability without parameters.'],
                ['name' => 'Result can be saved to EOC database', 'description' => 'Tests successful persistence of search results.'],
                ['name' => 'Domain learned from imports is trusted', 'description' => 'Verifies that learned domains are correctly applied.'],
                ['name' => 'Country wide search scope', 'description' => 'Checks geographic filtering for country-wide queries.'],
                ['name' => 'SearXNG engine integration', 'description' => 'Tests integration with self-hosted SearXNG.'],
                ['name' => 'Google Search engine integration', 'description' => 'Tests integration with Google Custom Search API.'],
                ['name' => 'Brave Search engine integration', 'description' => 'Tests integration with Brave Search API.'],
                ['name' => 'Unverified source handling', 'description' => 'Tests that unverified sources are surfaced appropriately.'],
                ['name' => 'Rejects malformed airport code without searching', 'description' => 'Verifies that a non-3-letter airport code shows a form error and no analytical report is produced.'],
                ['name' => 'Rejects unknown country without searching', 'description' => 'Verifies that a well-formed but unknown country code shows a form error and no search is run.'],
                ['name' => 'Result saved without tier label becomes unverified lead', 'description' => 'Verifies that saving a live result with no tier label creates an unverified-lead EoC event (strike inferred as airline_strike) and does not learn the publisher as a trusted domain.'],
                ['name' => 'Result saved with search date spans article and search dates', 'description' => 'Verifies that saving a follow-up article (published after the flight date) stores an event window spanning both the searched date and the article date, so the claim EOC checker can match the flight date.'],
                ['name' => 'Claim live search shows results for departure and arrival airports', 'description' => 'Verifies that the claim-page Live Search runs both the departure and arrival airport searches for the leg date and presents confirm-to-add results for each airport.'],
            ],
        ];

        $pdf = Pdf::loadView('reports.test_scenarios', $data);
        Storage::disk('public')->put('test-scenarios/LiveSearchTest.pdf', $pdf->output());
        $this->info('Generated: storage/app/public/test-scenarios/LiveSearchTest.pdf');
    }
}
