import { Head, Link } from '@inertiajs/react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import { Button } from '@/components/ui/button';
import type { PartyOption } from '@/components/searchable-party-select';
import type { StationSelectOption } from '@/components/searchable-station-select';
import type { VehicleSelectOption } from '@/components/searchable-vehicle-select';
import {
    PartloadInwardRegisterForm,
    type PartloadInwardRegisterFormUrls,
} from '@/pages/partload/inwards/partload-inward-register-form';

type Props = {
    nextInwardNumber: string;
    defaultDate: string;
    defaultToStationId: string | null;
    stationOptions: StationSelectOption[];
    vehicleOptions: VehicleSelectOption[];
    driverOptions: PartyOption[];
    partyOptions: PartyOption[];
    agentOptions: PartyOption[];
    goodsTypes: Array<{ id: string; name: string }>;
    urls: PartloadInwardRegisterFormUrls;
};

export default function PartloadInwardsCreate({
    nextInwardNumber,
    defaultDate,
    defaultToStationId,
    stationOptions,
    vehicleOptions,
    driverOptions,
    partyOptions,
    agentOptions,
    goodsTypes,
    urls,
}: Props) {
    return (
        <>
            <Head title="Create Inward Register" />
            <AppIndexPage>
                <AppIndexListCard
                    title="Create Inward Register"
                    toolbar={
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.index}>Inward Register</Link>
                        </Button>
                    }
                >
                    <PartloadInwardRegisterForm
                        mode="create"
                        nextInwardNumber={nextInwardNumber}
                        defaultDate={defaultDate}
                        defaultToStationId={defaultToStationId}
                        stationOptions={stationOptions}
                        vehicleOptions={vehicleOptions}
                        driverOptions={driverOptions}
                        partyOptions={partyOptions}
                        agentOptions={agentOptions}
                        goodsTypes={goodsTypes}
                        urls={urls}
                    />
                </AppIndexListCard>
            </AppIndexPage>
        </>
    );
}
