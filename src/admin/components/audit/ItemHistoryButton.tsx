import { Slot } from '@/app/slots';

/**
 * Botão "Histórico" de um item (produto, pedido...). O histórico de alterações
 * é do DROPE Delivery PRO: sem ele, nada aparece aqui.
 */
export interface ItemHistoryButtonProps {
    type: string;
    id: number | string;
    label?: string;
    className?: string;
    [key: string]: unknown;
}

export function ItemHistoryButton(props: ItemHistoryButtonProps) {
    return <Slot name="audit.item-history" {...props} />;
}

export default ItemHistoryButton;
