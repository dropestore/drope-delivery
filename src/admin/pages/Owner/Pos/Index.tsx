import type { PosPageProps } from '@/types/pos';
import OwnerLayout from '@/layouts/OwnerLayout';
import PosWorkspace from '@/components/pos/PosWorkspace';

const ENDPOINTS = { quote: '/dashboard/pos/quote', store: '/dashboard/pos/orders' };

/** PDV do dono (/dashboard/pos): a mesma tela de venda da equipe, dentro do painel. */
export default function PosIndex(props: PosPageProps) {
    return (
        <OwnerLayout title="PDV (Balcão)" fullWidth>
            <PosWorkspace {...props} endpoints={ENDPOINTS} title="PDV · Balcão" />
        </OwnerLayout>
    );
}
