import { Head, Link } from '@inertiajs/react';
import { AppIndexListCard, AppIndexPage } from '@/components/app-index-page';
import type { PartyOption } from '@/components/searchable-party-select';
import type { StationSelectOption } from '@/components/searchable-station-select';
import type { VehicleSelectOption } from '@/components/searchable-vehicle-select';
import { Button } from '@/components/ui/button';
import {
    PartloadInwardRegisterForm,
    type InwardRegisterDetail,
    type PartloadInwardRegisterFormUrls,
} from '@/pages/partload/inwards/partload-inward-register-form';

type Props = {
    inward: InwardRegisterDetail;
    defaultDate: string;
    stationOptions: StationSelectOption[];
    vehicleOptions: VehicleSelectOption[];
    driverOptions: PartyOption[];
    partyOptions: PartyOption[];
    agentOptions: PartyOption[];
    goodsTypes: Array<{ id: string; name: string }>;
    urls: PartloadInwardRegisterFormUrls & { show: string };
};

export default function PartloadInwardEdit({
    inward,
    defaultDate,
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
            <Head title={`Edit Inward ${inward.inward_number}`} />
            <AppIndexPage>
                <AppIndexListCard
                    title={`Edit Inward ${inward.inward_number}`}
                    toolbar={
                        <Button asChild variant="outline" size="sm">
                            <Link href={urls.show}>Back</Link>
                        </Button>
                    }
                >
                    <PartloadInwardRegisterForm
                        mode="edit"
                        inward={inward}
                        defaultDate={defaultDate}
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
