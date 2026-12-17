import { Link, useForm } from '@inertiajs/react';
import { Loader2, PackagePlus, Puzzle, Save } from 'lucide-react';
import OwnerLayout from '@/layouts/OwnerLayout';
import { PageHeader, Section, StickyActions } from '@/components/panel';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/toast-notification';
import type { PageProps } from '@/types';
import ProductForm, { type CategoryOption, type ProductFormData } from './ProductForm';
import { parseBrlToCents } from './form-kit';
import { detailsFormData, detailsPayload } from './details-kit';

interface Props extends PageProps {
    categories: CategoryOption[];
}

const FORM_ID = 'product-create-form';

export default function ProductCreate({ categories }: Props) {
    const form = useForm<ProductFormData>({
        name: '',
        description: '',
        price: '',
        category_id: '',
        pricing_display_mode: 'show',
        is_available: true,
        is_featured: false,
        manage_stock: false,
        stock_quantity: '',
        image: null,
        ...detailsFormData(),
    });

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();

        // Campos que extensões põem no form (formas de venda e etiquetas do PRO) vão como estão.
        form.transform((data) => ({
            ...data,
            price: parseBrlToCents(data.price),
            category_id: parseInt(data.category_id, 10),
            stock_quantity: data.stock_quantity ? parseInt(data.stock_quantity, 10) : null,
            ...detailsPayload(data),
        }));

        form.post('/dashboard/products', {
            forceFormData: true,
            onError: () => toast.error('Confira os campos destacados antes de salvar.'),
        });
    };

    return (
        <OwnerLayout title="Novo produto">
            <div className="mx-auto max-w-6xl">
                <PageHeader
                    back={{ href: '/dashboard/products', label: 'Voltar para os produtos' }}
                    icon={PackagePlus}
                    title="Novo produto"
                    description="Preencha as informações abaixo. À direita você vê como o produto vai aparecer para o cliente."
                />

                <ProductForm
                    form={form}
                    categories={categories}
                    existingImage={null}
                    formId={FORM_ID}
                    onSubmit={handleSubmit}
                    after={
                        <Section
                            icon={Puzzle}
                            title="Adicionais e complementos"
                            description="Molhos, bordas, sabores e outras escolhas do cliente."
                            className="animate-fade-up stagger"
                            style={{ '--i': 7 } as React.CSSProperties}
                        >
                            <div className="flex items-start gap-3 rounded-xl border border-dashed border-border bg-subtle p-4 text-sm text-muted-foreground">
                                <Puzzle className="mt-0.5 size-4 shrink-0 text-brand" />
                                <p>
                                    Salve o produto primeiro. Depois disso, esta área libera para você criar grupos de adicionais, por exemplo, “Escolha o molho” ou
                                    “Adicione bacon”.
                                </p>
                            </div>
                        </Section>
                    }
                />

                <StickyActions message="Revise as informações e crie o produto.">
                    <Button variant="ghost" render={<Link href="/dashboard/products" />} nativeButton={false}>
                        Cancelar
                    </Button>
                    <Button type="submit" form={FORM_ID} variant="brand" disabled={form.processing}>
                        {form.processing ? <Loader2 className="animate-spin" /> : <Save />}
                        {form.processing ? 'Salvando…' : 'Criar produto'}
                    </Button>
                </StickyActions>
            </div>
        </OwnerLayout>
    );
}
