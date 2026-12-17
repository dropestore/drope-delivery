import { useRef, useState, type CSSProperties } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { Copy, Loader2, PencilLine, Save, Trash2 } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { PageHeader, StickyActions } from '@/components/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { toast } from '@/components/ui/toast-notification';
import ExtrasBuilder from '@/components/owner/ExtrasBuilder';
import { ItemHistoryButton } from '@/components/audit/ItemHistoryButton';
import type { ExtraGroup } from '@/components/owner/ExtraGroupCard';
import type { PageProps } from '@/types';
import ProductForm, { type CategoryOption, type PricingMode, type ProductFormData } from './ProductForm';
import { formatBrlInput, imageUrl, parseBrlToCents } from './form-kit';
import { detailsFormData, detailsPayload, type ProductDetailsValues } from './details-kit';

interface Product extends ProductDetailsValues {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    price: number;
    image: string | null;
    category_id: number;
    sort_order: number;
    is_available: boolean;
    is_featured: boolean;
    pricing_display_mode: PricingMode;
    manage_stock: boolean;
    stock_quantity: number;
    extra_groups: ExtraGroup[];
}

interface Props extends PageProps {
    product: Product;
    categories: CategoryOption[];
    global_extra_groups?: ExtraGroup[];
}

const FORM_ID = 'product-edit-form';

export default function ProductEdit({ product, categories, global_extra_groups = [] }: Props) {
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);

    const form = useForm<ProductFormData>({
        name: product.name,
        description: product.description ?? '',
        price: product.price > 0 ? formatBrlInput(String(product.price)) : '',
        category_id: String(product.category_id),
        pricing_display_mode: product.pricing_display_mode,
        is_available: product.is_available,
        is_featured: product.is_featured,
        manage_stock: product.manage_stock,
        stock_quantity: product.stock_quantity > 0 ? String(product.stock_quantity) : '',
        image: null,
        ...detailsFormData(product),
    });

    // Quantidade em estoque como estava no último salvar: só vai para o servidor se o lojista mudar
    // (vendas feitas com a tela aberta não são desfeitas; o servidor não mexe no que não chega).
    const savedStock = useRef(form.data.stock_quantity);

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        const sentStock = form.data.stock_quantity;

        // Campos que extensões põem no form (formas de venda e etiquetas do PRO) vão como estão.
        form.transform((data) => {
            const { stock_quantity, ...rest } = data;
            return {
                ...rest,
                _method: 'PATCH',
                price: parseBrlToCents(data.price),
                category_id: parseInt(data.category_id, 10),
                ...(stock_quantity !== savedStock.current ? { stock_quantity: stock_quantity ? parseInt(stock_quantity, 10) : 0 } : {}),
                ...detailsPayload(data),
            };
        });

        form.post(`/dashboard/products/${product.id}`, {
            forceFormData: true,
            onSuccess: () => {
                savedStock.current = sentStock;
                form.setDefaults(); // o que está na tela agora é o salvo: some o "alterações não salvas".
            },
            onError: () => toast.error('Confira os campos destacados antes de salvar.'),
        });
    };

    const [isDuplicating, setIsDuplicating] = useState(false);

    /** Cópia pausada logo abaixo deste produto; abre a edição da cópia. */
    const duplicate = () => {
        setIsDuplicating(true);
        router.post(`/dashboard/products/${product.id}/duplicate`, {}, {
            onError: () => toast.error('Não foi possível duplicar o produto. Tente de novo.'),
            onFinish: () => setIsDuplicating(false),
        });
    };

    const handleDuplicate = () => {
        if (form.isDirty) {
            toast.confirm('Você tem alterações não salvas. A cópia é feita do que já está salvo. Duplicar mesmo assim?', duplicate);
            return;
        }
        duplicate();
    };

    const handleDelete = () => {
        setIsDeleting(true);
        router.delete(`/dashboard/products/${product.id}`, {
            onFinish: () => {
                setIsDeleting(false);
                setDeleteOpen(false);
            },
        });
    };

    return (
        <OwnerLayout title="Editar produto">
            <div className="mx-auto max-w-6xl">
                <PageHeader
                    back={{ href: '/dashboard/products', label: 'Voltar para os produtos' }}
                    icon={PencilLine}
                    title="Editar produto"
                    description={
                        <>
                            Altere as informações de <span className="font-semibold text-foreground">“{product.name}”</span>. As mudanças aparecem no cardápio
                            assim que você salvar.
                        </>
                    }
                    actions={
                        <>
                            <Badge variant={product.is_available ? 'success' : 'secondary'} className="h-8 px-3">
                                <span className={product.is_available ? 'size-1.5 rounded-full bg-success' : 'size-1.5 rounded-full bg-muted-foreground'} />
                                {product.is_available ? 'À venda agora' : 'Pausado'}
                            </Badge>
                            <ItemHistoryButton type="product" id={product.id} title={`Histórico do produto ${product.name}`} />
                            <Button type="button" variant="outline" onClick={handleDuplicate} disabled={isDuplicating}>
                                {isDuplicating ? <Loader2 className="animate-spin" /> : <Copy />}
                                Duplicar
                            </Button>
                            <Button type="button" variant="destructive" onClick={() => setDeleteOpen(true)}>
                                <Trash2 />
                                Excluir
                            </Button>
                        </>
                    }
                />

                <ProductForm
                    form={form}
                    categories={categories}
                    existingImage={imageUrl(product.image)}
                    formId={FORM_ID}
                    onSubmit={handleSubmit}
                    productId={product.id}
                    after={
                        <div className="animate-fade-up stagger" style={{ '--i': 7 } as CSSProperties}>
                            <ExtrasBuilder
                                productId={product.id}
                                categoryId={product.category_id}
                                groups={product.extra_groups ?? []}
                                globalGroups={global_extra_groups}
                            />
                        </div>
                    }
                />

                <StickyActions message={form.isDirty ? 'Você tem alterações não salvas.' : 'Edite os campos e salve quando terminar.'}>
                    <Button variant="ghost" render={<Link href="/dashboard/products" />} nativeButton={false}>
                        Cancelar
                    </Button>
                    <Button type="submit" form={FORM_ID} variant="brand" disabled={form.processing}>
                        {form.processing ? <Loader2 className="animate-spin" /> : <Save />}
                        {form.processing ? 'Salvando…' : 'Salvar alterações'}
                    </Button>
                </StickyActions>
            </div>

            {/* Confirmação de exclusão */}
            <Dialog open={deleteOpen} onOpenChange={setDeleteOpen}>
                <DialogContent>
                    <DialogHeader>
                        <span className="mb-1 flex size-11 items-center justify-center rounded-2xl bg-danger-soft text-danger-text">
                            <Trash2 className="size-5" />
                        </span>
                        <DialogTitle>Excluir este produto?</DialogTitle>
                        <DialogDescription>
                            <strong className="font-semibold text-foreground">“{product.name}”</strong> sai do cardápio na hora. Isso não pode ser desfeito. Se quiser só tirar de venda por um tempo, desligue “À venda no cardápio”.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose render={<Button type="button" variant="outline" />}>Cancelar</DialogClose>
                        <Button type="button" variant="destructive" onClick={handleDelete} disabled={isDeleting}>
                            {isDeleting ? <Loader2 className="animate-spin" /> : <Trash2 />}
                            {isDeleting ? 'Excluindo…' : 'Excluir produto'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </OwnerLayout>
    );
}
