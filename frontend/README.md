# Zeus: frontend

Telas do Zeus em **Vue 3, Vuetify, Pinia, vue-router e axios**. É a mesma stack e o mesmo tema (verde-teal `#149d80`) do `xagro-workflow-frontend`. O front consome a API Symfony irmã (`zeus-api`, em `http://localhost:8091`).

```bash
npm install
npm run dev        # http://localhost:5185
```

## Telas

- **Negociar**, a tela principal: configuração de manejo (cliente, safra, cultura, área, oferta, lista, modalidade, vencimento, modo de ajuste). Em seguida vêm os produtos da oferta por segmento, com volume editável, MS% do produtor versus objetivo, desconto de oferta, preços e margem (estes dois só para Pricing). Depois a venda transacional e o rodapé de totais, onde o total negociado é editável e redistribuído proporcionalmente. Por fim, as validações de envio, salvar, duplicar, marcar como perdida e pedir ajuste coletivo.
- **Histórico**: negociações por status.
- **Ofertas**: lista e detalhe por fase. O rascunho é editável (produto, parâmetros e catalisadores) e a oferta ativa é só leitura (para mudar, copie).
- **Matriz** (Pricing): grade segmento × classe com o fator sobre a lista. Inclusão append-only e histórico.
- **Ajustes** (Aprovador): alçada do ajuste coletivo.

Todo cálculo é feito no servidor (`POST /api/pricing/simulate`). A tela só desenha o resultado.
