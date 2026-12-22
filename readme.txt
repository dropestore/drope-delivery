=== DROPE Delivery ===
Contributors: dropestore
Tags: delivery, restaurante, cardápio digital, pedidos online, pdv
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 3.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Seu delivery no WordPress: cardápio online com o seu link, gestor de pedidos ao vivo, PDV, Pix e avisos no WhatsApp. Sem taxa por pedido.

== Description ==

O DROPE Delivery transforma o seu site WordPress num delivery completo para restaurante, pizzaria, hamburgueria, lanchonete, açaí, padaria e mercado. O cliente pede pelo seu link, sem marketplace e sem comissão. Os pedidos chegam num gestor ao vivo, com som, e a equipe também vende no balcão pelo PDV.

= Cardápio online (a sua loja) =

* Páginas prontas: cardápio e acompanhamento do pedido, criadas com um clique. Funcionam com qualquer tema.
* Loja rápida, feita para o celular, com categorias, busca, fotos e adicionais (tamanhos, sabores e extras, com mínimo e máximo).
* Carrinho e pedido em poucos passos: entrega ou retirada, endereço pelo CEP, pagamento e observações.
* O cliente pode instalar a loja no celular, como um app.
* Página de acompanhamento com cada etapa do pedido.
* Widgets do Elementor, blocos e shortcodes para pôr o cardápio, categorias, produtos, botão do carrinho, horários e "aberto agora" onde você quiser.

= Pedidos e PDV =

* Gestor de pedidos ao vivo, em quadro ou lista, com som a cada pedido novo.
* Etapas do pedido: Novo, Confirmado, Aguardando retirada, Em entrega e Finalizado. O cancelamento pede o motivo.
* Histórico com busca e filtros.
* PDV para vender no balcão e por telefone, com o mesmo cardápio e os mesmos preços.
* Impressão do pedido em impressora térmica (bobina de 58 e 80 mm) e matricial de 76 mm.

= Cardápio do seu jeito =

* Categorias, produtos e adicionais, com fotos e preços.
* Dias e horários de venda por categoria e por produto (almoço, fim de semana).
* Acabou um item? Pause o produto ou a categoria com um toque.

= Entrega, horários e pagamento =

* Taxa de entrega por bairro ou por faixa de CEP, pedido mínimo e retirada na loja.
* Horário de funcionamento com abertura e fechamento automáticos, e os botões para abrir ou fechar agora.
* Pix com a sua chave (QR Code e copia e cola), dinheiro com troco e maquininha na entrega. Não precisa de gateway de pagamento.

= Clientes e vendas =

* Lista de clientes com histórico, total gasto e exportação.
* Cupons de desconto: porcentagem ou valor fixo, pedido mínimo, limite de uso, primeira compra e validade.
* Boas-vindas: cupom de primeira compra para quem entra na loja pela primeira vez.

= WhatsApp (opcional) =

Conecte uma conta do Drope CRM para mandar dois avisos: pedido novo para a loja e confirmação para o cliente. Nada é enviado antes de você conectar a conta.

= Feito para crescer =

* Tabelas próprias no banco de dados. Não precisa do WooCommerce.
* Pronto para milhares de pedidos: cada pedido é gravado por inteiro ou não é gravado, e nada demorado roda enquanto o cliente espera.
* Rede de sites (multisite): cada site é uma loja separada, com os seus próprios dados.

= DROPE Delivery PRO e extensões =

Precisa de mais? O [DROPE Delivery PRO](https://dropestore.com/drope-delivery/?utm_source=plugin&utm_medium=readme&utm_content=pro#pro) tem pagamento online (Pix automático e cartão), pedidos agendados, estoque, etiquetas, atacado, pack, ofertas no carrinho, entregadores, funcionários, taxa por distância, relatórios completos, impressão automática, etapas do seu jeito, WhatsApp automático, banners, pixels, histórico de alterações e assistentes de IA (MCP).

As extensões resolvem uma necessidade de cada vez: tela da cozinha (KDS), mesas com QR Code, app com notificações, roleta, raspadinha, cartão fidelidade, cashback, indicação, níveis VIP, campanhas no WhatsApp, recuperação de carrinho, avaliações, atendente com IA, gateways do WooCommerce, webhooks e API.

O grátis funciona sozinho, sem prazo e sem limite de pedidos. O que é pago fica em plugins separados.

== Installation ==

1. Baixe o plugin em https://dropestore.com/downloads/drope-delivery.
2. No WordPress, abra Plugins → Adicionar novo → Enviar plugin, escolha o zip, instale e ative.
3. A tela "Boas-vindas" abre com o passo a passo: criar as páginas da loja, pôr o logo, os horários, as formas de pagamento e a entrega.
4. Monte o cardápio: categorias, produtos e adicionais.
5. Divulgue o link da loja e deixe a tela Pedidos aberta no computador ou no celular.

== Frequently Asked Questions ==

= Preciso do WooCommerce? =

Não. O DROPE Delivery tem cardápio, carrinho, pagamento e pedidos próprios. Para usar os gateways do WooCommerce, existe uma extensão paga.

= Tem taxa por pedido? =

Não. Com o Pix na sua chave, o dinheiro cai direto na sua conta.

= A loja mostra "Feito com DROPE Delivery"? =

Sim, na versão grátis: um selo discreto no fim do cardápio, do perfil e do acompanhamento do pedido, com link para o site da DROPE. É só um link, que não carrega nada de fora. Com o PRO você escolhe se ele aparece, em Configurações › Aparência.

= Funciona com o meu tema e com o Elementor? =

Sim. As páginas da loja funcionam com qualquer tema. Se preferir, monte a sua com os widgets do Elementor, os blocos ou os shortcodes.

= Preciso de uma conta no Drope CRM? =

Não. Os avisos no WhatsApp são opcionais. Sem a conta, o plugin funciona normalmente e nada é enviado ao Drope CRM.

= Como recebo as versões novas? =

Pelo próprio WordPress, na tela Plugins, como em qualquer plugin. Elas vêm do site da DROPE.

= Funciona em rede de sites (multisite)? =

Sim. Cada site da rede é uma loja separada, com as suas tabelas, configurações e pedidos.

= O que acontece com os dados se eu apagar o plugin? =

Pedidos, cardápio, clientes, cupons e configurações ficam no banco de dados. Apagar sem querer ou reinstalar não apaga a loja. Para apagar tudo, ponha `define( 'DROPE_DELIVERY_REMOVE_ALL_DATA', true );` no wp-config.php antes de excluir o plugin: as tabelas, as opções e os cargos da equipe saem, e as páginas da loja vão para a lixeira.

= Como atendo um pedido de exclusão de dados (LGPD)? =

O plugin participa das ferramentas de privacidade do WordPress: sugere um texto para a sua política (Configurações → Privacidade) e inclui os dados do cliente em Ferramentas → Exportar dados pessoais e Ferramentas → Apagar dados pessoais. O cliente é achado pelo e-mail do cadastro, depois que a loja confirma na ficha que o e-mail é mesmo dele (um e-mail digitado num pedido não prova isso). Se o pedido veio pelo telefone, use "Apagar dados pessoais" na ficha do cliente. Os pedidos continuam nos relatórios, sem dizer de quem são. O saldo não usado e a saída das promoções são mantidos, e o plugin diz o que ficou e por quê.

= Onde está o código-fonte dos arquivos compilados? =

O painel e a loja são escritos em TypeScript (React no painel, Alpine.js na loja) e compilados com Vite e Tailwind CSS para assets/admin e assets/storefront. O código original vai junto, na pasta src.

== External services ==

= Drope CRM =

O plugin pode se conectar ao Drope CRM (https://dropecrm.com), uma plataforma de atendimento pelo WhatsApp, para conectar o número da loja, mandar mensagens sobre os pedidos e salvar os clientes como contatos. É opcional: nada é enviado até o dono da loja conectar uma conta na tela "WhatsApp e CRM", colando um token de API. Todos os pedidos saem do servidor do site e se identificam como "DropeDelivery-WordPress/<versão>".

O que é enviado e quando:

* Ao conectar a conta: o token de API, para validar a conta. Ele também vai no cabeçalho Authorization de todos os outros pedidos.
* Ao conectar o WhatsApp: o nome do aparelho ("drope-" + nome curto da loja) e, se o dono digitar, o número do WhatsApp da loja, para criar a conexão e receber o QR Code ou o código. Só em sites acessíveis pela internet, vai também o endereço de webhook do site (/wp-json/drope-delivery/v1/webhooks/crm), para o Drope CRM avisar quando o WhatsApp conecta ou desconecta.
* Com a tela "WhatsApp e CRM" aberta: o código do aparelho, para mostrar a situação da conexão.
* A cada pedido novo, com "Pedido novo para a loja" ligado: para o WhatsApp da loja, o número do pedido, itens e observações, forma de pagamento, entrega ou retirada, tempo estimado e total.
* A cada pedido novo, com "Confirmação para o cliente" ligada: para o telefone do cliente, o número e a etapa do pedido, itens e observações, forma de pagamento, entrega ou retirada, tempo estimado, total, link de acompanhamento, nome da loja e nome do cliente.
* Para cada cliente que pede, com "Salvar clientes no Drope CRM" ligado (no máximo uma vez a cada 30 dias por cliente), e para os clientes antigos quando o dono pedir: telefone, nome e os campos "Origem" (DROPE Delivery) e "Loja" (nome da loja).
* Quando uma extensão instalada (ex.: Cashback, Fidelidade) tem um aviso ligado em "Avisos das extensões": para o telefone do cliente (ou o WhatsApp da loja, nos avisos para a loja), o texto do aviso com o nome do cliente, número do pedido, nome e link da loja e os dados do aviso (ex.: valor do cashback, código do cupom). Quem saiu das promoções não recebe os avisos de promoção.
* Enquanto um aviso de promoção de extensão estiver ligado e o Drope CRM ainda não souber disso (ao abrir a tela, ao conectar o WhatsApp ou na conferência diária; só em sites acessíveis pela internet): o evento de webhook "messages.received", junto com os de conexão e QR Code, para o cliente poder sair respondendo SAIR.
* Quando o dono toca em "Enviar teste": para o WhatsApp da loja, a mensagem com dados de exemplo.
* Quando um cliente responde com a palavra de sair ou de voltar (SAIR / VOLTAR; só quando o site pede ao Drope CRM as mensagens recebidas, com o DROPE Delivery PRO, a extensão Campanhas ou um aviso de promoção de extensão ligado, e só em sites acessíveis pela internet): para o telefone do cliente, uma confirmação com o nome da loja. Os avisos do pedido continuam.
* Ao desconectar: os pedidos para remover o webhook e o aparelho que o plugin criou.

Endereços de entrega, e-mails, documentos, dados de cartão ou de pagamento e senhas nunca são enviados.

As mensagens recebidas dos clientes (só quando o PRO, a Campanhas ou um aviso de promoção de extensão pede) são conferidas só para achar a palavra de sair ou de voltar, e o texto não é guardado. O site guarda os telefones que saíram das promoções, com a data e o jeito (WhatsApp, painel ou importação).

Termos de uso do Drope CRM: https://dropecrm.com/termos
Política de privacidade do Drope CRM: https://dropecrm.com/politica
Documentação da API: https://dropecrm.com/client/api-docs

= ViaCEP =

Quando o cliente (ou a equipe, no balcão) digita um CEP para a entrega, o servidor do site pergunta ao ViaCEP (https://viacep.com.br), um serviço público e gratuito, a rua, o bairro e a cidade. Só o CEP é enviado: nenhum dado do cliente. O pedido se identifica como "DropeDelivery-WordPress/<versão>", sem o endereço do site. O navegador do cliente nunca fala com o ViaCEP. As respostas ficam guardadas no site por 30 dias.

O ViaCEP não pede conta e não publica termos de uso nem política de privacidade (página do serviço: https://viacep.com.br).

= Google Maps =

O perfil da loja mostra o endereço. Só quando o visitante toca em "Ver no mapa", a página carrega um mapa do Google (https://maps.google.com), com a busca pelo endereço da loja (rua, cidade e estado). O Google recebe então esse endereço e o que qualquer navegador manda ao abrir uma página dele: o IP do visitante, dados do navegador, o endereço da página e os cookies do Google, se houver. Nada é carregado do Google antes do toque. O botão "Como chegar" é um link comum, que abre o Google Maps em outra aba com o endereço da loja como destino.

Termos de Serviço do Google: https://policies.google.com/terms
Termos adicionais do Google Maps: https://maps.google.com/help/terms_maps/
Política de Privacidade do Google: https://policies.google.com/privacy

= Atualizações do plugin (dropestore.com) =

As versões novas vêm do site da DROPE (https://dropestore.com), onde o plugin é baixado. Quando o WordPress procura atualizações (duas vezes por dia, ou quando um administrador abre Plugins ou Atualizações), o servidor do site lê https://dropestore.com/updates/drope-delivery/info.json, no máximo uma vez a cada 6 horas (ou quando o administrador manda verificar de novo). O zip só é baixado, da mesma pasta, quando o administrador atualiza o plugin ou ligou a atualização automática do WordPress.

Só a versão do plugin e a do WordPress são enviadas, no User-Agent ("DROPE Delivery/<versão>; WordPress/<versão>"): nem o endereço do site, nem dados da loja ou dos clientes. Como em qualquer acesso, o servidor vê o IP do servidor do site.

== Changelog ==

= 3.0.1 =
Atualização de segurança. Atualize assim que puder.

* Segurança: um link preparado por outra pessoa podia fazer o painel, aberto por um administrador, executar ações no site, até criar outro administrador.
* Segurança: o texto do botão do carrinho e os shortcodes antigos convertidos pelo importador não podem mais virar código na página.
* Segurança: um pedido feito com o telefone de outra pessoa não muda mais o nome, o e-mail nem os endereços da ficha dela.
* Privacidade: exportar e apagar dados pelo e-mail só valem para o e-mail que a loja confirmou na ficha do cliente (Clientes → Editar).
* Privacidade: ao juntar pedidos, o link do outro pedido só aparece para quem fez os dois no mesmo aparelho. O painel avisa quando os nomes são diferentes.

Obrigado a Erik Debye (https://patchstack.com/database/researchers/b0c91d02-c8d7-4095-b316-b3eed0a60813), que encontrou e relatou essas falhas com responsabilidade.

= 3.0.0 =
* O DROPE Delivery foi refeito do zero: loja, gestor de pedidos, PDV e painel novos.
* Tabelas próprias, prontas para milhares de pedidos, e rede de sites (multisite).
* Os recursos pagos ficam no DROPE Delivery PRO e em extensões separadas, com uma licença por loja.

== Upgrade Notice ==

= 3.0.1 =
Atualização de segurança importante: corrige uma falha que permitia, com um link preparado, criar um administrador no site. Atualize agora.

= 3.0.0 =
Versão refeita do zero: faça um backup antes. Os dados do 2.x continuam no banco, e um aviso no painel importa tudo. Pagamento online, taxa por distância, estoque e etiquetas agora são do DROPE Delivery PRO. Os avisos de pedido no WhatsApp usam o Drope CRM.
