import { useState, type CSSProperties, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { Check, CircleAlert, Info, LoaderCircle, ShieldCheck, Trash2, X } from 'lucide-react';
import { HelpTip, Section } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { money, plural } from '@/lib/format';
import { panelJson } from '@/lib/panel';

/** GET /dashboard/customers/{id}/personal-data (Customers\Erasure::preview). */
interface Preview {
    orders: number;
    open_orders: string[];
    open_message: string | null;
    addresses: number;
    coupons: number;
    balance: number;
    opted_out: boolean;
    crm: boolean;
    others: { name: string; count: number }[];
    missing: string[];
}

interface Result {
    done: boolean;
    messages: string[];
}

/** O servidor para depois de 20 segundos e pede para continuar (cliente com muitos pedidos). */
const MAX_ROUNDS = 30;

function Lines({ title, items, icon: Icon, tone }: { title: string; items: ReactNode[]; icon: typeof Check; tone: string }) {
    return (
        <div>
            <p className="text-sm font-semibold text-foreground">{title}</p>
            <ul className="mt-1.5 space-y-1.5">
                {items.map((item, i) => (
                    <li key={i} className="flex items-start gap-2 text-sm leading-relaxed text-muted-foreground">
                        <Icon className={`mt-1 size-3.5 shrink-0 ${tone}`} aria-hidden />
                        <span className="min-w-0 break-words">{item}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function Warning({ children }: { children: ReactNode }) {
    return (
        <p className="flex items-start gap-2 rounded-xl bg-warning-soft px-3.5 py-2.5 text-sm leading-relaxed text-warning-text">
            <CircleAlert className="mt-1 size-3.5 shrink-0" aria-hidden />
            <span>{children}</span>
        </p>
    );
}

/** "DROPE Delivery Avaliações" → "Avaliações". */
function shortName(name: string): string {
    return name.replace(/^DROPE Delivery /, '');
}

function leaving(p: Preview): string[] {
    const out = ['O cadastro: nome, telefone, e-mail e observações.'];
    if (p.addresses > 0) out.push(`${plural(p.addresses, 'endereço salvo', 'endereços salvos')}.`);
    if (p.orders > 0) {
        out.push(`O nome, o telefone, o endereço e as observações de ${plural(p.orders, 'pedido', 'pedidos')}.`);
    }
    if (p.coupons > 0) {
        out.push(`${plural(p.coupons, 'cupom só dele deixa', 'cupons só dele deixam')} de funcionar.`);
    }
    if (p.others.length > 0) {
        out.push(`O que o PRO e as extensões guardam dele: ${p.others.map((o) => `${shortName(o.name)} (${o.count})`).join(', ')}.`);
    }
    return out;
}

function staying(p: Preview): string[] {
    const out: string[] = [];
    if (p.orders > 0) {
        out.push(
            `${p.orders === 1 ? 'O pedido' : `Os ${plural(p.orders, 'pedido', 'pedidos')}`}, sem dizer de quem: itens, valores, datas e forma de pagamento. A loja precisa deles para a contabilidade (LGPD, art. 16).`,
        );
    }
    if (p.balance > 0) {
        out.push(`O saldo de ${money(p.balance)}: o dinheiro é do cliente e continua no telefone dele até ser usado ou vencer.`);
    }
    if (p.opted_out) out.push('O pedido dele para não receber promoções, para a loja continuar respeitando.');
    return out;
}

/** Plugin excluído deixa as tabelas no banco, e só ele sabe apagar o que guardou. */
function leftWarning(names: string[]): string {
    const [subject, verb, each] =
        names.length === 1 ? ['O plugin', 'foi excluído ou está', ''] : ['Os plugins', 'foram excluídos ou estão', ' de cada um'];
    return `${subject} ${names.map(shortName).join(', ')} ${verb} numa versão antiga, e pode haver dados deste cliente no banco. Instale antes a versão mais nova${each} (não precisa ativar nem ter licença) e volte aqui: depois de apagar, não dá mais para achar esses dados.`;
}

/** Ficha do cliente: "Apagar dados pessoais" (LGPD), com a confirmação do que sai e do que fica. */
export function PersonalData({ customerId, name, style }: { customerId: number; name: string; style?: CSSProperties }) {
    const url = `/dashboard/customers/${customerId}/personal-data`;
    const [open, setOpen] = useState(false);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [erasing, setErasing] = useState(false);
    const [messages, setMessages] = useState<string[] | null>(null);

    const finished = messages !== null;
    const blocked = !!preview?.open_message;
    const who = name || 'Este cliente';

    async function load() {
        setPreview(null);
        setError(null);
        try {
            setPreview(await panelJson<Preview>('GET', url));
        } catch (e) {
            setError((e as Error).message);
        }
    }

    function start() {
        setOpen(true);
        void load();
    }

    async function erase() {
        setErasing(true);
        setError(null);
        const all: string[] = [];
        try {
            for (let round = 0; round < MAX_ROUNDS; round++) {
                const result = await panelJson<Result>('DELETE', url);
                all.push(...result.messages);
                if (result.done) {
                    setMessages([...new Set(all)]);
                    return;
                }
            }
            setError('Ainda falta uma parte. Toque em "Apagar dados pessoais" de novo para terminar.');
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setErasing(false);
        }
    }

    function change(next: boolean) {
        if (next || erasing) return;
        setOpen(false);
        // A ficha não existe mais.
        if (finished) router.visit('/dashboard/customers');
    }

    return (
        <Section
            title={
                <span className="flex items-center gap-1.5">
                    Dados pessoais
                    <HelpTip>
                        Pela LGPD, o cliente pode pedir para a loja apagar os dados dele. Os pedidos continuam nos relatórios, sem dizer de quem são.
                    </HelpTip>
                </span>
            }
            icon={ShieldCheck}
            className="animate-fade-up stagger"
            style={style}
        >
            <p className="text-sm leading-relaxed text-muted-foreground">
                O cliente pediu para apagar os dados dele? Antes de apagar, você vê o que sai e o que fica.
            </p>
            <Button variant="destructive" size="sm" className="mt-3" onClick={start}>
                <Trash2 />
                Apagar dados pessoais
            </Button>

            <Dialog open={open} onOpenChange={change}>
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>{finished ? 'Dados pessoais apagados' : 'Apagar dados pessoais'}</DialogTitle>
                        <DialogDescription>
                            {finished
                                ? 'Anote o que ficou, se o cliente perguntar.'
                                : blocked
                                  ? `Ainda não dá para apagar os dados de ${who}.`
                                  : `${who} sai do cadastro da loja. Não dá para desfazer.`}
                        </DialogDescription>
                    </DialogHeader>

                    {finished ? (
                        messages.length > 0 ? (
                            <Lines title="O que ficou e o que falta fazer" items={messages} icon={Info} tone="text-muted-foreground" />
                        ) : (
                            <p className="text-sm leading-relaxed text-muted-foreground">Não ficou nada guardado deste cliente.</p>
                        )
                    ) : preview ? (
                        blocked ? (
                            <Warning>{preview.open_message}</Warning>
                        ) : (
                            <div className="space-y-4">
                                {preview.missing.length > 0 && <Warning>{leftWarning(preview.missing)}</Warning>}
                                <Lines title="O que sai" items={leaving(preview)} icon={X} tone="text-danger-text" />
                                {staying(preview).length > 0 && (
                                    <Lines title="O que fica" items={staying(preview)} icon={Check} tone="text-success-text" />
                                )}
                                {preview.crm && (
                                    <Lines
                                        title="Faça você também"
                                        items={['Este cliente foi enviado ao Drope CRM: apague o contato dele por lá.']}
                                        icon={CircleAlert}
                                        tone="text-warning-text"
                                    />
                                )}
                            </div>
                        )
                    ) : error ? null : (
                        <div className="space-y-2.5" aria-label="Carregando">
                            <Skeleton className="h-4 w-24" />
                            <Skeleton className="h-4 w-full" />
                            <Skeleton className="h-4 w-4/5" />
                            <Skeleton className="h-4 w-full" />
                        </div>
                    )}

                    {error && (
                        <p role="alert" className="text-sm leading-relaxed text-danger-text">
                            {error}
                        </p>
                    )}

                    <DialogFooter>
                        {finished ? (
                            <Button variant="default" onClick={() => change(false)}>
                                Voltar para clientes
                            </Button>
                        ) : (
                            <>
                                <Button variant="ghost" onClick={() => change(false)} disabled={erasing}>
                                    {blocked ? 'Fechar' : 'Cancelar'}
                                </Button>
                                {!preview && error && (
                                    <Button variant="outline" onClick={() => void load()}>
                                        Tentar de novo
                                    </Button>
                                )}
                                {preview && !blocked && (
                                    <Button variant="destructive" onClick={() => void erase()} disabled={erasing}>
                                        {erasing ? <LoaderCircle className="animate-spin" /> : <Trash2 />}
                                        {erasing ? 'Apagando…' : 'Apagar dados pessoais'}
                                    </Button>
                                )}
                            </>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Section>
    );
}
