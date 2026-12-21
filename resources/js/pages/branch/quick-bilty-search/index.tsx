import { Head } from '@inertiajs/react';
import { Receipt } from 'lucide-react';
import { useEffect, useState } from 'react';
import { QuickBiltySearchBox } from '@/components/quick-bilty/quick-bilty-search-box';
import { QuickBiltyResultsTable } from '@/components/quick-bilty/quick-bilty-results-table';
import { QuickBiltyDetailDashboard } from '@/components/quick-bilty/quick-bilty-detail-dashboard';
import { QuickBiltyConnectedSections } from '@/components/quick-bilty/quick-bilty-connected-sections';
import type {
    QuickBiltyHit,
    QuickBiltyOverview,
} from '@/components/quick-bilty/types';

type PageProps = {
    query: string;
    results: QuickBiltyHit[];
    overview: QuickBiltyOverview | null;
    urls: {
        index: string;
        results: string;
    };
};

export default function QuickBiltySearchPage({
    query,
    results,
    overview,
    urls,
}: PageProps) {
    const [liveQuery, setLiveQuery] = useState(query);
    const hasQuery = liveQuery.trim() !== '';
    const showResultsList = query.trim() !== '' && !overview;

    useEffect(() => {
        setLiveQuery(query);
    }, [query]);

    return (
        <>
            <Head title="Quick Bilty Search" />

            <div
                className="app-index-page mx-auto flex min-h-0 w-full max-w-6xl flex-1 flex-col gap-3 p-3 sm:p-4"
                data-testid="quick-bilty-search-page"
            >
                <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="text-xl font-semibold text-foreground">
                            Quick Bilty Search
                        </h1>
                        <p className="text-base text-muted-foreground">
                            Search by bilty number, vehicle, party, invoice or
                            challan to open a quick overview.
                        </p>
                    </div>
                    <div className="w-full sm:max-w-md">
                        <QuickBiltySearchBox
                            initialQuery={query}
                            resultsUrl={urls.results}
                            indexUrl={urls.index}
                            autofocus={!overview}
                            shownLrNumber={overview?.identity.lr_number}
                            onQueryChange={setLiveQuery}
                        />
                    </div>
                </div>

                {!hasQuery && !overview ? (
                    <div className="flex flex-1 items-center justify-center">
                        <div
                            className="flex w-full flex-col items-center gap-2 rounded-xl border border-dashed border-border bg-muted/40 px-3 py-8 text-center text-base text-muted-foreground"
                            data-testid="quick-bilty-prompt"
                        >
                            <Receipt
                                className="size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <p>
                                Enter a bilty, vehicle, party, invoice or
                                challan to search.
                            </p>
                        </div>
                    </div>
                ) : null}

                {showResultsList ? (
                    <QuickBiltyResultsTable results={results} />
                ) : null}

                {overview ? (
                    <div
                        className="space-y-3"
                        data-testid="quick-bilty-overview"
                    >
                        <QuickBiltyDetailDashboard
                            dashboard={overview.dashboard}
                            lifecycleStages={overview.lifecycle.stages}
                        />
                        <QuickBiltyConnectedSections
                            sections={overview.connected}
                        />
                    </div>
                ) : null}
            </div>
        </>
    );
}
