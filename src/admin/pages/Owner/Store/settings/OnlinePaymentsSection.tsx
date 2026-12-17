import { Check, CreditCard, TriangleAlert } from 'lucide-react';
import { LockedFeature, useModuleActive } from '@/components/panel';
import { useSettings } from './context';
import { Callout, SectionIntro } from './ui';

const BULLETS = [
    'Pix com QR Code e confirmação automática',
    'Cartão de crédito no site, à vista ou parcelado',
    'O pedido só entra na cozinha depois de pago',
    'Estorno pelo painel ao cancelar um pedido pago',
];

/**
 * Pagamento online: os gateways (Mercado Pago) são do DROPE Delivery PRO. Com o recurso liberado,
 * o PRO preenche o slot com as contas e a escolha de quem cobra o Pix e o cartão (campo
 * "gateways", no mesmo "Salvar"). Sem ele, a loja recebe pelo Pix da chave e na entrega.
 */
export function OnlinePaymentsSection() {
    const settings = useSettings();
    const active = useModuleActive('gateways');

    return (
        <div className="space-y-5">
            <SectionIntro
                icon={CreditCard}
                title="Pagamento online"
                description="Receba Pix com confirmação automática e cartão pela internet. O dinheiro cai direto na sua conta."
            />

            <OnlineOrphansNotice />

            <LockedFeature
                module="gateways"
                product="pro"
                slot="store.settings.gateways"
                slotProps={{ ...settings }}
                title="Pix automático e cartão na loja"
                description="O cliente paga pelo site ao finalizar e o pedido é confirmado sozinho, com a sua conta do Mercado Pago."
            />

            {!active && (
                <ul className="grid gap-2.5 rounded-2xl border border-border bg-card p-5 sm:grid-cols-2">
                    {BULLETS.map((b) => (
                        <li key={b} className="flex items-start gap-2.5 text-sm text-muted-foreground">
                            <Check className="mt-0.5 size-4 shrink-0 text-success" strokeWidth={2.5} />
                            <span>{b}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/**
 * Pedidos esperando um Pix ou cartão de um gateway que saiu (licença do PRO vencida, PRO
 * desativado): ninguém mais confere esses pagamentos sozinho. Some quando o gateway volta.
 */
export function OnlineOrphansNotice() {
    const { store } = useSettings();
    const orphans = store.online_orphans;
    if (!orphans || orphans.count <= 0) return null;

    const list = orphans.orders.map((n) => `#${n}`).join(', ');
    const more = orphans.count - orphans.orders.length;

    return (
        <Callout
            tone="warning"
            icon={TriangleAlert}
            title={orphans.count === 1 ? '1 pedido esperando pagamento online' : `${orphans.count} pedidos esperando pagamento online`}
        >
            <p>
                O Pagamento online não está ativo, então a loja não fica sabendo sozinha quando esses clientes pagam
                {list && (
                    <>
                        {' '}
                        ({list}
                        {more > 0 && ` e mais ${more}`})
                    </>
                )}
                . Confira na sua conta de pagamento e confirme o pagamento no pedido. Ao renovar a licença do DROPE Delivery PRO, os
                pagamentos que chegaram são confirmados sozinhos.
            </p>
        </Callout>
    );
}
