<?php

namespace DropeDelivery\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Transforma números da loja em dicas práticas, em português simples.
 *
 * Cada dica tem: id, tom (success|warning|danger|info|brand|violet), ícone, título,
 * mensagem, ação opcional (rótulo + link) e um número de destaque opcional.
 * As regras usam limites conservadores para não "alarmar" com poucos dados.
 */
final class Insights
{
    public const WEEKDAYS = ['segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado', 'domingo'];
    public const WEEKDAYS_PLURAL = ['segundas', 'terças', 'quartas', 'quintas', 'sextas', 'sábados', 'domingos'];
    public const MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    /** @var list<array> */
    private array $list = [];

    // ─── Dashboard (visão de hoje + últimos 30 dias) ────────────────────────

    /**
     * @param  array  $c  contexto montado pelo OwnerDashboardService
     * @return list<array>
     */
    public function dashboard(array $c, int $limit = 6): array
    {
        $this->list = [];
        /** @var \DateTimeImmutable $now */
        $now      = $c['now'];
        $features = $c['features'] ?? [];
        $weekday  = self::WEEKDAYS[(int) $now->format('N') - 1];
        $hourNow  = (int) $now->format('G');

        // 1) Pedido atrasado
        $oldest = $c['live']['oldest'] ?? null;
        if ($oldest && $oldest['minutes'] >= 40) {
            $this->add('late-order', 100, 'danger', 'clock',
                "Pedido #{$oldest['order_number']} esperando há " . $this->minutes($oldest['minutes']),
                'É o pedido mais antigo em andamento. Confira antes que o cliente reclame.',
                ['label' => 'Ver pedidos', 'href' => '/dashboard/gerenciar-pedidos'],
                $this->minutes($oldest['minutes']));
        }

        // 2) Loja fechada em horário de movimento
        $store = $c['store'] ?? null;
        $row   = $c['heatmap'][(int) $now->format('N') - 1] ?? [];
        $rowMax = $row ? max($row) : 0;
        if ($store && ! $store['is_open'] && $rowMax >= 3) {
            $cell = $row[(int) $now->format('G')] ?? 0;
            if ($cell >= max(2, $rowMax * 0.4)) {
                $this->add('closed-peak', 95, 'danger', 'moon',
                    'Loja fechada em horário de movimento',
                    "Nas últimas semanas, {$weekday} por volta das {$hourNow}h costuma ter pedidos. Se puder, abra a loja agora.",
                    ['label' => 'Ver horários', 'href' => '/dashboard/store/hours']);
            }
        }

        // 3) WhatsApp desconectado
        if (! empty($features['whatsapp']) && ($c['whatsapp']['has_device'] ?? false) && ! ($c['whatsapp']['connected'] ?? true)) {
            $this->add('whatsapp-off', 90, 'danger', 'whatsapp',
                'Seu WhatsApp está desconectado',
                'Os clientes não estão recebendo as mensagens automáticas do pedido. Reconecte em poucos segundos.',
                ['label' => 'Reconectar', 'href' => '/dashboard/whatsapp']);
        }

        // 4) Ritmo de hoje vs. dia típico
        $typical = $c['typical'] ?? null;
        $today   = $c['today'] ?? null;
        if ($typical && $today && $typical['samples'] >= 2 && $typical['total'] > 0) {
            $expected = $typical['cumulative'][(int) $now->format('G')] ?? 0;
            $share    = $expected / $typical['total'];
            if ($expected > 0 && $share >= 0.15) {
                $ratio = $today['revenue'] / $expected;
                $pct   = (int) round(abs($ratio - 1) * 100);
                if ($ratio >= 1.2) {
                    $this->add('pace-up', 62, 'success', 'flame',
                        "Hoje está {$pct}% acima do normal",
                        "Para uma {$weekday}, você já vendeu mais do que costuma até este horário. Garanta que a equipe dê conta.",
                        null, '+' . $pct . '%');
                } elseif ($ratio <= 0.7) {
                    $this->add('pace-down', 76, 'warning', 'trending-down',
                        "Movimento {$pct}% abaixo do normal",
                        "Para uma {$weekday}, as vendas estão mais fracas que o comum até agora. Um cupom relâmpago ou uma mensagem para seus clientes pode ajudar.",
                        $this->reactivationAction($features), '-' . $pct . '%');
                }
            }
        }

        // 5) Melhor dia do mês
        $month = $c['month'] ?? null;
        // Só vale com histórico: ao menos 3 dias com vendas antes de hoje (senão "melhor dia" com 1 pedido não diz nada).
        if ($month && $today && $today['revenue'] > 0 && (int) $now->format('j') >= 3
            && ($month['days_with_sales'] ?? 0) >= 3 && ($month['best_previous_day'] ?? 0) > 0
            && $today['revenue'] > $month['best_previous_day']) {
            $this->add('best-day', 72, 'success', 'sparkles',
                'Hoje já é o melhor dia do mês!',
                'Você já vendeu mais do que em qualquer outro dia deste mês. Continue assim!',
                null, $this->money($today['revenue']));
        }

        // 6) Meta natural: superar o mês passado
        if ($month && ($month['prev_total'] ?? 0) > 0 && ($month['projection'] ?? null) !== null && (int) $now->format('j') >= 5) {
            $prevName = self::MONTHS[(int) $now->modify('first day of last month')->format('n') - 1];
            if ($month['projection'] >= $month['prev_total']) {
                $pct = (int) round(($month['projection'] / $month['prev_total'] - 1) * 100);
                $this->add('month-ahead', 50, 'success', 'target',
                    'No ritmo atual, você supera o mês passado',
                    "A previsão é fechar o mês com {$this->money($month['projection'])}, contra {$this->money($month['prev_total'])} em {$prevName}.",
                    null, $pct > 0 ? '+' . $pct . '%' : null);
            } else {
                $missing = $month['prev_total'] - $month['revenue'];
                $daysLeft = max(1, $month['days_left']);
                if ($missing > 0) {
                    $this->add('month-behind', 58, 'brand', 'target',
                        'Faltam ' . $this->money($missing) . ' para igualar ' . $prevName,
                        'Isso dá cerca de ' . $this->money((int) ceil($missing / $daysLeft)) . " por dia nos {$daysLeft} " . ($daysLeft === 1 ? 'dia que resta' : 'dias que restam') . '. Campanhas e cupons ajudam a acelerar.',
                        $this->reactivationAction($features));
                }
            }
        }

        $last30 = $c['last30'] ?? null;
        $prev30 = $c['prev30'] ?? null;

        // 7) Tendência de faturamento (30 dias)
        if ($last30 && $prev30 && $prev30['orders'] >= 15) {
            $g = StoreAnalytics::growth($last30['revenue'], $prev30['revenue']);
            if ($g !== null && $g >= 10) {
                $this->add('trend-up', 44, 'success', 'trending-up',
                    "Vendas cresceram {$this->pct($g)} em 30 dias",
                    'Comparado aos 30 dias anteriores. Ótimo sinal: mantenha o que está funcionando.',
                    ['label' => 'Ver relatórios', 'href' => '/dashboard/reports'], '+' . $this->pct($g));
            } elseif ($g !== null && $g <= -10) {
                $this->add('trend-down', 66, 'warning', 'trending-down',
                    'Vendas caíram ' . $this->pct(abs($g)) . ' em 30 dias',
                    'Comparado aos 30 dias anteriores. Trazer de volta quem já comprou é o caminho mais rápido.',
                    $this->reactivationAction($features), '-' . $this->pct(abs($g)));
            }
        }

        // 8) Ticket médio
        if ($last30 && $prev30 && $prev30['orders'] >= 20 && $last30['orders'] >= 10) {
            $g = StoreAnalytics::growth($last30['avg_ticket'], $prev30['avg_ticket']);
            if ($g !== null && $g <= -8) {
                $this->add('ticket-down', 55, 'warning', 'wallet',
                    'Ticket médio caiu ' . $this->pct(abs($g)),
                    'Cada pedido está saindo mais barato que antes. Sugira uma bebida ou sobremesa no carrinho para aumentar o valor.',
                    ! empty($features['orderbump'])
                        ? ['label' => 'Criar oferta no carrinho', 'href' => '/dashboard/order-bumps/create']
                        : ['label' => 'Ver produtos', 'href' => '/dashboard/products'],
                    '-' . $this->pct(abs($g)));
            } elseif ($g !== null && $g >= 8) {
                $this->add('ticket-up', 32, 'success', 'wallet',
                    'Ticket médio subiu ' . $this->pct($g),
                    'Seus clientes estão gastando mais por pedido do que nos 30 dias anteriores.',
                    null, '+' . $this->pct($g));
            }
        }

        // 9) Cancelamentos
        $cancel = $c['cancel30'] ?? null;
        if ($cancel && $cancel['count'] >= 3 && $cancel['rate'] >= 8) {
            $this->add('cancellations', 70, 'warning', 'alert',
                $this->pct($cancel['rate']) . ' dos pedidos foram cancelados',
                'Nos últimos 30 dias você deixou de vender ' . $this->money($cancel['lost']) . '. Confira produtos em falta e se a loja abre nos horários certos.',
                ['label' => 'Ver histórico', 'href' => '/dashboard/orders'], $this->pct($cancel['rate']));
        }

        // 10) Tempo de preparo
        $prep = $c['prep30'] ?? null;
        if ($prep !== null && $prep >= 50) {
            $this->add('prep-slow', 48, 'warning', 'clock',
                'Pedidos levam ' . $this->minutes($prep) . ' em média',
                'Do pedido até a finalização, nos últimos 30 dias. Rapidez é o que o cliente mais valoriza no delivery.',
                ['label' => 'Ver pedidos', 'href' => '/dashboard/gerenciar-pedidos'], $this->minutes($prep));
        }

        // 11) Clientes que sumiram
        $inactive = $c['inactive'] ?? null;
        if ($inactive && $inactive['count'] >= 5) {
            $potential = $inactive['count'] * $inactive['avg_ticket'];
            $this->add('inactive', 60, 'brand', 'repeat',
                "{$inactive['count']} clientes fiéis sumiram",
                'Eles pediram 2 vezes ou mais, mas não voltam há mais de 30 dias. Um cupom especial pode trazer de volta até ' . $this->money($potential) . '.',
                $this->reactivationAction($features), (string) $inactive['count']);
        }

        // 12) Cardápio sem foto / sem descrição
        $catalog = $c['catalog'] ?? null;
        if ($catalog && $catalog['no_image'] > 0) {
            $n = $catalog['no_image'];
            $this->add('no-photo', 52, 'brand', 'image',
                $n === 1 ? '1 produto está sem foto' : "{$n} produtos estão sem foto",
                'Fotos deixam o cardápio mais apetitoso e ajudam o cliente a decidir mais rápido.',
                ['label' => 'Adicionar fotos', 'href' => '/dashboard/products']);
        }
        if ($catalog && $catalog['no_description'] >= 3) {
            $this->add('no-description', 28, 'info', 'package',
                "{$catalog['no_description']} produtos sem descrição",
                'Conte o que vem no prato (ingredientes, tamanho, serve quantas pessoas). Isso evita dúvidas e reclamações.',
                ['label' => 'Ver produtos', 'href' => '/dashboard/products']);
        }

        // 13) Produtos parados
        $stagnant = $c['stagnant'] ?? null;
        if ($stagnant && $stagnant['count'] >= 3) {
            $names = implode(', ', array_slice(array_column($stagnant['items'], 'name'), 0, 2));
            $this->add('stagnant', 36, 'info', 'package',
                "{$stagnant['count']} produtos não vendem há 30 dias",
                "Ex.: {$names}. Destaque com uma promoção ou tire do cardápio para deixá-lo mais simples.",
                ['label' => 'Revisar cardápio', 'href' => '/dashboard/products']);
        }

        // 14) Dependência de um produto
        $top = $c['top'][0] ?? null;
        if ($top && $last30 && $last30['orders'] >= 20 && $top['share'] >= 35) {
            $this->add('concentration', 40, 'info', 'star',
                "{$top['name']} é " . $this->pct($top['share']) . ' das suas vendas',
                'Ter um campeão é ótimo! Crie combos com ele para vender outros itens junto.',
                ! empty($features['orderbump']) ? ['label' => 'Criar oferta', 'href' => '/dashboard/order-bumps/create'] : null,
                $this->pct($top['share']));
        }

        // 15) Horário de pico
        $peak = $this->peak($c['heatmap'] ?? []);
        if ($peak && $peak['total'] >= 20) {
            $this->add('peak', 34, 'violet', 'flame',
                'Seu pico: ' . self::WEEKDAYS_PLURAL[$peak['weekday']] . " às {$peak['hour']}h",
                'É quando mais chegam pedidos (últimas 8 semanas). Deixe equipe e estoque prontos antes desse horário.');
        }

        // 16) Avaliações
        $reviews = $c['reviews'] ?? null;
        if ($reviews && $reviews['total'] >= 5 && $reviews['avg'] !== null && $reviews['avg'] < 4) {
            $this->add('reviews-low', 56, 'warning', 'star',
                'Sua nota média é ' . number_format($reviews['avg'], 1, ',', '') . ' de 5',
                'Leia as últimas avaliações e veja o que dá para melhorar. Responder o cliente também ajuda.',
                ['label' => 'Ver avaliações', 'href' => '/dashboard/reviews'], number_format($reviews['avg'], 1, ',', '') . ' de 5');
        } elseif ($reviews && $reviews['total'] >= 10 && $reviews['avg'] !== null && $reviews['avg'] >= 4.6) {
            $this->add('reviews-good', 20, 'success', 'star',
                'Clientes amam sua loja: ' . number_format($reviews['avg'], 1, ',', '') . ' de 5',
                empty($c['google_review_url'])
                    ? 'Aproveite: cadastre o link de avaliação do Google para que eles avaliem lá também.'
                    : "Média de {$reviews['total']} avaliações. Continue caprichando!",
                empty($c['google_review_url']) ? ['label' => 'Configurar', 'href' => '/dashboard/reviews'] : null);
        }

        // 17) Recursos de venda não usados
        if (! empty($features['coupons']) && ($c['coupons_active'] ?? 1) === 0 && ($last30['orders'] ?? 0) >= 1) {
            $this->add('coupons-none', 26, 'brand', 'ticket',
                'Você não tem nenhum cupom ativo',
                'Um cupom de primeira compra é uma ótima forma de atrair novos clientes.',
                ['label' => 'Criar cupom', 'href' => '/dashboard/coupons/create']);
        }
        if (! empty($features['orderbump']) && ($c['bumps_active'] ?? 1) === 0 && ($catalog['available'] ?? 0) >= 5) {
            $this->add('bumps-none', 24, 'brand', 'gift',
                'Venda mais em cada pedido',
                'Ofertas no carrinho sugerem um item extra (bebida, sobremesa) bem na hora de fechar o pedido.',
                ['label' => 'Criar oferta', 'href' => '/dashboard/order-bumps/create']);
        }

        return $this->result($limit);
    }

    // ─── Relatórios (período escolhido) ─────────────────────────────────────

    /**
     * @param  array  $r  dados do período montados pelo StoreReportService
     * @return list<array>
     */
    public function period(array $r, array $features = []): array
    {
        $this->list = [];
        $cur  = $r['totals'];
        $prev = $r['previous'];
        $days = max(1, (int) $r['days']);

        if ($cur['orders'] === 0) {
            $this->add('empty', 100, 'info', 'calendar',
                'Nenhuma venda neste período',
                'Escolha outro período acima para ver seus números.');

            return $this->result(1);
        }

        // Faturamento vs período anterior
        $g = StoreAnalytics::growth($cur['revenue'], $prev['revenue']);
        if ($g !== null && $prev['orders'] >= 5) {
            if ($g >= 5) {
                $this->add('rev-up', 60, 'success', 'trending-up',
                    "Faturamento {$this->pct($g)} maior",
                    "Você vendeu {$this->money($cur['revenue'])}, contra {$this->money($prev['revenue'])} no período anterior de mesmo tamanho.",
                    null, '+' . $this->pct($g));
            } elseif ($g <= -5) {
                $driver = $this->driver($cur, $prev);
                $this->add('rev-down', 80, 'warning', 'trending-down',
                    'Faturamento ' . $this->pct(abs($g)) . ' menor',
                    "Você vendeu {$this->money($cur['revenue'])}, contra {$this->money($prev['revenue'])} no período anterior. {$driver}",
                    $this->reactivationAction($features), '-' . $this->pct(abs($g)));
            }
        }

        // Dia da semana mais forte e mais fraco
        $byWd = $r['by_weekday'] ?? [];
        if ($days >= 14 && count(array_filter($byWd, fn ($w) => $w['avg'] > 0)) >= 4) {
            $sorted = $byWd;
            usort($sorted, fn ($a, $b) => $b['avg'] <=> $a['avg']);
            $best  = $sorted[0];
            $worst = end($sorted);
            if ($best['avg'] > 0) {
                $this->add('best-weekday', 45, 'violet', 'calendar',
                    'Seu dia mais forte: ' . self::WEEKDAYS_PLURAL[$best['weekday']],
                    'Em média ' . $this->money($best['avg']) . ' por ' . self::WEEKDAYS[$best['weekday']] . '. Garanta estoque e equipe reforçada nesse dia.');
            }
            if ($worst['avg'] > 0 && $best['avg'] > $worst['avg'] * 2.5) {
                $this->add('worst-weekday', 50, 'brand', 'zap',
                    ucfirst(self::WEEKDAYS_PLURAL[$worst['weekday']]) . ' vendem bem menos',
                    'Em média ' . $this->money($worst['avg']) . ' por dia. Uma promoção exclusiva desse dia (ex.: "' . ucfirst(self::WEEKDAYS[$worst['weekday']]) . ' do combo") pode equilibrar a semana.',
                    ! empty($features['coupons']) ? ['label' => 'Criar cupom', 'href' => '/dashboard/coupons/create'] : null);
            }
        }

        // Horário de pico
        $peak = $this->peak($r['heatmap'] ?? []);
        if ($peak && $peak['total'] >= 10) {
            $this->add('peak', 40, 'violet', 'flame',
                'Pico de pedidos: ' . self::WEEKDAYS_PLURAL[$peak['weekday']] . " às {$peak['hour']}h",
                'Veja o mapa de calor abaixo para planejar equipe, estoque e promoções nos horários certos.');
        }

        // Curva ABC
        $abc = $r['abc'] ?? null;
        if ($abc && $abc['total_products'] >= 5) {
            $this->add('abc', 44, 'info', 'star',
                "{$abc['a_count']} produtos fazem 80% do seu faturamento",
                'São seus campeões: nunca deixe faltar, capriche nas fotos e use-os em combos. Os outros ' . ($abc['total_products'] - $abc['a_count']) . ' produtos vendem bem menos.',
                null, "{$abc['a_count']} de {$abc['total_products']}");
        }

        // Clientes novos × recorrentes
        $cust = $r['customers'] ?? null;
        if ($cust && $cust['total'] >= 10) {
            $newShare = $cust['new'] / $cust['total'] * 100;
            if ($newShare >= 60) {
                $this->add('many-new', 42, 'success', 'users',
                    $this->pct($newShare) . ' dos clientes são novos',
                    'Ótimo para crescer! Agora o desafio é fazê-los voltar: um cupom para o 2º pedido funciona muito bem.',
                    ! empty($features['coupons']) ? ['label' => 'Criar cupom', 'href' => '/dashboard/coupons/create'] : null);
            } elseif ($newShare <= 20) {
                $this->add('few-new', 54, 'brand', 'rocket',
                    'Poucos clientes novos (' . $this->pct($newShare) . ')',
                    'Sua base fiel está segurando as vendas. Para crescer, divulgue o link da loja no Instagram e ofereça cupom de primeira compra.',
                    ! empty($features['coupons']) ? ['label' => 'Criar cupom', 'href' => '/dashboard/coupons/create'] : null);
            }
        }

        // Cancelamentos
        $cancel = $r['cancellations'] ?? null;
        if ($cancel && $cancel['count'] >= 3 && $cancel['rate'] >= 8) {
            $this->add('cancellations', 70, 'warning', 'alert',
                $this->pct($cancel['rate']) . ' dos pedidos foram cancelados',
                'Você deixou de vender ' . $this->money($cancel['lost']) . ' no período.',
                ['label' => 'Ver histórico', 'href' => '/dashboard/orders'], $this->pct($cancel['rate']));
        }

        // Descontos
        $gross = $cur['revenue'] + $cur['discounts'];
        if ($gross > 0 && $cur['discounts'] / $gross >= 0.12) {
            $this->add('discounts', 52, 'warning', 'ticket',
                'Descontos somam ' . $this->pct($cur['discounts'] / $gross * 100) . ' das vendas',
                'Você concedeu ' . $this->money($cur['discounts']) . ' em descontos. Confira se os cupons estão trazendo clientes novos ou só reduzindo sua margem.',
                ! empty($features['coupons']) ? ['label' => 'Ver cupons', 'href' => '/dashboard/coupons'] : null);
        }

        // Tempo de preparo
        if (($r['prep_minutes'] ?? null) !== null && $r['prep_minutes'] >= 50) {
            $this->add('prep-slow', 46, 'warning', 'clock',
                'Pedidos levam ' . $this->minutes($r['prep_minutes']) . ' em média',
                'Do pedido até a finalização. Veja em qual etapa os pedidos ficam parados mais tempo.');
        }

        return $this->result(6);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /** Pico (dia da semana + hora) de um mapa de calor 7×24. */
    public function peak(array $matrix): ?array
    {
        $best = null;
        $total = 0;
        foreach ($matrix as $wd => $hours) {
            foreach ($hours as $h => $count) {
                $total += $count;
                if ($best === null || $count > $best['count']) {
                    $best = ['weekday' => (int) $wd, 'hour' => (int) $h, 'count' => (int) $count];
                }
            }
        }

        return $best && $best['count'] > 0 ? $best + ['total' => $total] : null;
    }

    /** Explica se a queda veio de menos pedidos ou de pedidos mais baratos. */
    private function driver(array $cur, array $prev): string
    {
        $og = StoreAnalytics::growth($cur['orders'], $prev['orders']);
        $tg = StoreAnalytics::growth($cur['avg_ticket'], $prev['avg_ticket']);
        if ($og !== null && $tg !== null) {
            if ($og < 0 && abs($og) >= abs($tg)) {
                return 'O principal motivo foi o número de pedidos (' . $this->pct(abs($og)) . ' menos).';
            }
            if ($tg < 0) {
                return 'O principal motivo foi o valor de cada pedido (ticket ' . $this->pct(abs($tg)) . ' menor).';
            }
        }

        return '';
    }

    private function reactivationAction(array $features): ?array
    {
        if (! empty($features['campaigns'])) {
            return ['label' => 'Enviar campanha', 'href' => '/dashboard/campaigns/create'];
        }
        if (! empty($features['coupons'])) {
            return ['label' => 'Criar cupom', 'href' => '/dashboard/coupons/create'];
        }

        return ['label' => 'Ver clientes', 'href' => '/dashboard/customers'];
    }

    private function add(string $id, int $priority, string $tone, string $icon, string $title, string $message, ?array $action = null, ?string $metric = null): void
    {
        $this->list[] = compact('id', 'priority', 'tone', 'icon', 'title', 'message', 'action', 'metric');
    }

    private function result(int $limit): array
    {
        usort($this->list, fn ($a, $b) => $b['priority'] <=> $a['priority']);

        return array_map(function ($i) {
            unset($i['priority']);

            return $i;
        }, array_slice($this->list, 0, $limit));
    }

    public function money(int|float $cents): string
    {
        $v = $cents / 100;
        if (abs($v) >= 100000) {
            return 'R$ ' . number_format($v / 1000, 0, ',', '.') . ' mil';
        }

        return 'R$ ' . number_format($v, abs($v) >= 1000 ? 0 : 2, ',', '.');
    }

    private function pct(float|int $v): string
    {
        $v = abs($v) >= 10 ? round($v) : round($v, 1);

        return str_replace('.', ',', (string) $v) . '%';
    }

    private function minutes(int $m): string
    {
        if ($m >= 60) {
            $h = intdiv($m, 60);
            $r = $m % 60;

            return $r > 0 ? "{$h}h{$r}min" : "{$h}h";
        }

        return "{$m} min";
    }
}
