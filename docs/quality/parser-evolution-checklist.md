# Parser — Inventário e roadmap evolutivo

**Status:** plano temporário de trabalho, não certificação de release.  
**Data de referência:** 2026-12-01.  
**Revisão auditada da main:** `4652de33285b50ed08a01013cd2a30ac557cae9e` (PR #124).  
**Branch de acompanhamento:** `planning/parser-evolution-checklist`.

## 1. Regras de manutenção

- Este documento é a referência de continuidade entre chats, revisões e PRs. Atualizar nesta branch após cada entrega, sem levar alterações de produção para ela.
- Os checklists da seção 3 registram **existência de implementação**, não certificação integral. Os checklists das seções 5–7 registram **aceitação de entregas futuras**.
- Marcar `[x]` em uma entrega de roadmap somente depois de verificar código, testes, revisão exata, resultado dos gates pertinentes e merge na main. Registrar PR, SHA, execução e limitações na linha de evidência ou no histórico abaixo.
- Não marcar certificação por existência de uma classe, merge isolado, teste sintético, MSI agregado ou resultado histórico. Manter itens experimentais e parciais explícitos.
- Identificadores por domínio são estáveis. Não renumerar ou excluir pendências para simular progresso. Acrescentar subitens quando surgirem novos requisitos; reabrir uma entrega se houver regressão.
- Preservar o gate integral do Infection (90% MSI e covered MSI, dois workers, timeout de 5 s, fonte e mutadores completos); diagnósticos distribuídos não são certificação.
- Antes de retomar qualquer etapa, ler este arquivo e conferir o estado atual da main. Trabalhar em branches próprias a partir da main; não usar a branch de planejamento como base de código.

## 2. Linha de base e histórico

| PRs | Entregas integradas |
|---|---|
| #3–12 | Robustez, recursos, AST, streaming e recuperação |
| #13–16 | PHP 8.5 parcial e NoDiscard |
| #17–24 | CFG, Data Flow e tipos |
| #25–35 | Memória abstrata, aliases, heap e referências |
| #36–55 | Arrays, COW e referências aninhadas |
| #56–60 | Shapes, presença, chaves dinâmicas e efeitos |
| #61–77 | Resolução nominal, efeitos e interprocedural |
| #78–100 | Consolidação semântica e remediação comportamental |
| #101–121 | Certificação P0, testes de mutação e correções |
| #122–124 | DevKit, evidências, distribuição e eficiência do CI |

Inventário da árvore auditada: 267 arquivos PHP de produção, 111 componentes sob src/Semantic, 83 sob src/AST e 167 arquivos PHP de testes/fixtures (131 de integração). Contagens não medem maturidade.

Evidências históricas verificadas, sem extrapolação para outra revisão:
- [CI integral 46676367705](https://github.com/KaririCode-PHP/parser/actions/runs/46676367705), main `7a953e9`: 1.979 testes, 126.886 assertions, 12.753 mutantes, 11.619 eliminados por testes e 1.010 escapados; cobertura de mutação 100%, covered MSI arredondado 92%.
- [CI 46678973850](https://github.com/KaririCode-PHP/parser/actions/runs/46678973850), PR #123: captura e reconciliação de eventos completas em cada execução; comparação revelou um mutante ausente em ConstantExpressionRules.php (LogicalAndAllSubExprNegation, bfcc675c41da8fe4a212aceee8c270c8), e 72 transições de status. Equivalência entre execuções **não** comprovada. Histórico 15503439393.
- [Piloto 46689231946](https://github.com/KaririCode-PHP/parser/actions/runs/46689231946), PR #124, `d0501c5`: seis runners, measured_process_runtime, 333,628 s de caminho crítico, 1.473,523 s acumulados, 12.754 mutantes, 11.601 eliminados, 1.011 escapados, 84 erros, 57 timeouts e 1 skipped; MSI 92,07245%, strict (métrica do adaptador) 91,62550%, cobertura 100%. Referência not_compared. Não confundir essa métrica com certificação strict de Infection.
- [DevKit v1.3.1](https://github.com/KaririCode-PHP/devkit/releases/tag/v1.3.1): publicado e integrado; PHAR SHA-256 1833ad0491ad8cf1e8746bdff7413339cd235a35eb3f7307de3737bce004988f.
- CI da revisão auditada [46691549462](https://github.com/KaririCode-PHP/parser/actions/runs/46691549462) confirmado aprovado: ambos jobs PHP 8.4/8.5, 1.979 testes e 126.894 assertions por suíte, 12.753 mutantes, 11.607 kills, 1.010 escaped, 80 errors, 41 timeouts, 15 skipped, MSI 92,07% e cobertura de mutação 100%. Dependency Review ignorado no push. Não certifica P0 integral.
- [Diagnóstico strict 46678973984](https://github.com/KaririCode-PHP/parser/actions/runs/46678973984), PR #123: 5s MSI 91,67%, 15s MSI 91,66%; ambos exit 0, remanescentes não resolvidos. Manter timeout de 5s.
- A proteção efetiva dos required status checks não foi comprovada; revisão independente G3 e release do registro de códigos são dependências distintas.

## 3. Inventário de capacidades existentes

Marcação [x] nesta seção significa que há implementação localizada (inclusive experimental), não que a capacidade esteja plenamente certificada. [ ] significa escopo ausente ou incompleto. Os limites são parte do contrato.

### 3.1 Lexer e infraestrutura sintática
- [x] Lexer PHP próprio; tokenização streaming.
- [x] TokenCursor com janela deslizante, lookahead e backtracking.
- [x] Interpolação, heredoc e nowdoc.
- [x] ResourceLimits, limites de tokens, AST e profundidade.
- [x] Cancelamento cooperativo e fuzzing isolado.
- [ ] Lexer incremental com checkpoints de estado lexical.
- [ ] Preservação integral de trivia e texto.

### 3.2 Parser e gramática
- [x] Pratt/TDOP; parsing tolerante e recuperação de erros.
- [x] Gramática PHP 8.4 e Property Hooks.
- [x] PHP 8.5: Pipe Operator, Clone With e Void Cast.
- [x] PHP 8.5: regras de constant expressions e NoDiscard em escopo parcial.
- [ ] Certificação integral da gramática e semântica PHP 8.4/8.5.
- [ ] PHP 8.6: Partial Function Application e demais mudanças pertinentes.
- [ ] Parsing incremental real. IncrementalParser atual estima limites textuais; não reutiliza subárvores.

### 3.3 AST e transformação
- [x] AST tipada, Visitor, TraversalLifecycle e transformação de interpolações.
- [x] Spans e posições, PrettyPrinter estrito e round-trip semântico.
- [ ] Verificação integral de todos os NodeKinds e representações alternativas.
- [ ] Format-preserving printer.
- [ ] CST lossless e Green/Red Trees.
- [ ] Conversão interoperável bidirecional com nikic.

### 3.4 Fluxo e domínios de controle
- [x] CFG de statements: if, loops, foreach, switch, break/continue multinível.
- [x] CFG excepcional limitado: try/catch/finally.
- [x] Worklist Solver, ponto fixo, transferência sensível a arestas.
- [ ] CFG de expressões com ordem de avaliação e exceções.
- [ ] Goto/labels e demais transferências não suportadas.
- [ ] Dominadores, pós-dominadores, dominance frontiers e SSA.
- [ ] Certificação geral de convergência e limites.

### 3.5 Memória abstrata
- [x] AbstractType, TypeEnvironment, must/may alias.
- [x] AbstractHeap, PointsToSet/State, cardinalidade de alocação e EscapeState.
- [x] Strong/weak updates, ReferenceCellState e invalidação conservadora.
- [x] Composição experimental HeapFlowState/PhpHeapTransfer.
- [x] Referências locais, de propriedades certificadas e de elementos de arrays (restritas).
- [ ] Provas automáticas abrangentes de acesso, identidade e efeitos.
- [ ] Referências tipadas, propriedades com hooks, efeitos mágicos e referências não certificadas.

### 3.6 Arrays
- [x] Array shapes required/optional/absent e refinamento de presença (PR #56–57).
- [x] Chaves dinâmicas limitadas, open shapes e tails por categoria (PR #58–59, #90).
- [x] COW experimental, valores aninhados, caminhos de referência e retirement.
- [x] Lifecycle seletivo, extração/inserção, backing cross-path e domínio físico unificado.
- [x] Literais reference-aware, unpack, referências explícitas e efeitos sequenciais.
- [ ] Widening abrangente e leis algébricas sob layouts, aliasing e saturação.
- [ ] Semântica completa de chaves/efeitos/referências não prováveis pelo modelo atual.

### 3.7 Semântica e interprocedural
- [x] NameBinder e SymbolTable.
- [x] LexicalContextIndex, NominalTypeResolver, DeclaredPropertyResolver e MethodDispatchResolver (restritos).
- [x] FunctionEffectSummary, efeitos transitivos, receiver-aware e condicionais.
- [x] CallGraphBuilder, SCCs, AutomaticReceiverInference e PredicateRefiner.
- [x] Especialização de funções/métodos, efeitos polimórficos, construtores e pós-condições.
- [x] NoDiscardFlowRules e NoDiscardRules::checkFlow opt-in.
- [ ] Pipeline semântico automático integrado com contratos de prova explícitos.
- [ ] Scope Graph completo, closures, classes anônimas, traits/enums e escopos condicionais.
- [ ] Índice global entre arquivos, resolução de símbolos e dependências Composer.
- [ ] Resumos recursivos convergentes e efeitos excepcionais abrangentes.

### 3.8 Qualidade e operações
- [x] Unit, Integration, Conformance; PHPStan max, Psalm 1, complexity budgets.
- [x] Infection integral com threshold 90/90, inventário, correlação e perfil de tempos.
- [x] Oráculos diferenciais com nikic e casos selecionados de Zend.
- [x] SBOM, secret scan, DevKit 1.3.1 e Preflight PHP 8.4/8.5.
- [x] Piloto adaptativo de seis runners e experimentos pesados somente sob demanda.
- [ ] Certificação strict e equivalência de população/resultados.
- [ ] Corpus Zend completo, benchmarks competitivos e testes de edição incremental.
- [ ] Proteção bloqueante verificada, revisão independente G3 e certificação de release.

## 4. Arquitetura-alvo (proposta)

Source Document → streaming/incremental lexer → lossless CST (Green/Red) → Typed AST estável → Scope Graph + CFG/SSA → Semantic Analysis Engine (types, points-to, heap, aliases, escape, array shapes, call graph, effects) → Project Semantic Index → diagnósticos, refatoração, interoperabilidade, printer e IDE/LSP.

Não reescrever o Pratt Parser nem substituir a AST atual sem ADR e evidência. O protótipo CST deve preceder a conclusão do format-preserving printer. SSA não pode pressupor independência de variáveis quando há aliases e efeitos PHP.

Referências competitivas e técnicas (para estudo, não alegação de superioridade):
- [nikic/PHP-Parser](https://github.com/nikic/PHP-Parser): AST, visitantes, resolução de nomes, format-preserving printing.
- [Tree-sitter PHP](https://github.com/tree-sitter/tree-sitter-php): CST e incrementalidade.
- [Microsoft Tolerant PHP Parser](https://github.com/microsoft/tolerant-php-parser): fidelidade textual e recuperação.
- [php-ast](https://github.com/nikic/php-ast) e Zend: oráculos versionados, não equivalência automática.
- [PHPStan type system](https://phpstan.org/developing-extensions/type-system) e [Psalm](https://github.com/vimeo/psalm): análise de tipos e extensibilidade.
- [Rust Analyzer syntax](https://rust-analyzer.github.io/book/contributing/syntax.html): árvores lossless e compartilhamento estrutural.
- [PHP 8.6 release](https://www.php.net/releases/8_6_0.php), [anúncio de 19/11/2026](https://news-web.php.net/php.announce/518), [PFA v2](https://wiki.php.net/rfc/partial_function_application_v2) e [optional placeholders](https://wiki.php.net/rfc/partial_function_application_optional_placeholder). Inventariar mudanças normativas completas antes de declarar suporte.

## 5. P0 — Certificação do núcleo

### P0-EVIDENCE — Consolidated Acceptance Ledger (primeira frente)
- [ ] **P0-EVIDENCE** — Consolidar ledger, QD, README, roadmap e evidências por revisão.
  - [x] Reconstruir inventário inicial e preservar em branch dedicada.
  - [ ] Atualizar evidências na main com os runs exatos, corrigir métricas históricas e status.
  - [ ] Associar capacidades a arquivos, PRs, testes, precondições e limitações.
  - [ ] Formalizar critérios por domínio, responsáveis e rastreabilidade; registrar gaps de documentação.
  - [ ] Validar links e conformance; merge e CI da atualização.
  - Evidência: Candidato P0-EVIDENCE `af25650a31d6a79b46d06497f5b29770679dd704`: README, QD, SPEC-003, ledger e capability acceptance map atualizados. Verificação de 44 âncoras de teste e 14 paths explícitos sem ausências. [Preflight 46698245983](https://github.com/KaririCode-PHP/parser/actions/runs/46698245983). Preflight PHP 8.4 e 8.5 aprovado; [PR #125](https://github.com/KaririCode-PHP/parser/pull/125) aberta, CI integral e merge pendentes. Checkboxes de aceitação permanecem abertos.

### P0-MUTATION — Semantic residual remediation
- [ ] **P0-MUTATION** — Remediar sobreviventes relevantes com testes de comportamento.
  - [ ] Reconciliar inventário por revisão e priorizar defeitos semânticos sobre alterações cosméticas.
  - [ ] Investigar ConstantExpressionRules, ControlFlowBuilder, HeapFlowState, PhpHeapTransfer, ArraySnapshot, NoDiscardRules e NominalTypeResolver.
  - Em andamento: `ConstantExpressionBoundaryContractsTest` (26 casos, 23 parametrizados e três adicionais); candidato `423f5b38656db005c468aec0c010ce396b6c3b6c`, [Preflight](https://github.com/KaririCode-PHP/parser/actions/runs/46699126540). Contratos públicos de sobreposição inclusive, precedência dos passes, severidade, varredura e isolamento de inicializadores. Sem alteração de produção e sem alegação de mutante eliminado até medir. O mutante ausente de população continua sendo obrigação P0-STABILITY distinta. Preflight PHP 8.4/8.5 aprovado; PR #126 aberta, CI integral e merge pendentes.
  - Em andamento: ControlFlowBuilder bounded work (`f07830fc3d56d0353b71219a1c857d013fcbaab9`), correção de sequência após rejeição, pré-validação de listas de expressão, cobrança de casos vazios e quatro regressões com contagem de checkpoints. [Preflight 46699699745](https://github.com/KaririCode-PHP/parser/actions/runs/46699699745). Sem alteração de limites, API ou thresholds. Aguardar evidência antes de fechar a entrega. Preflight PHP 8.4/8.5 aprovado; [PR #127](https://github.com/KaririCode-PHP/parser/pull/127) aberta; CI integral e merge pendentes.
  - Em andamento: HeapFlowState receiver refinement (`0cb8ccb868b5a6657873ae8095800129a2aa88a2`), restrição a regiões de objeto pertencentes ao conjunto points-to finito, rejeição de regiões desconhecidas/não-heap/não-objeto e slots internos de array. Três testes públicos de regressão; [Preflight](https://github.com/KaririCode-PHP/parser/actions/runs/46700212830). Não declarar eliminação de mutantes sem evidência. Preflight PHP 8.4/8.5 aprovado; [PR #128](https://github.com/KaririCode-PHP/parser/pull/128) aberta, CI integral e merge pendentes.
  - Em andamento: PhpHeapTransfer reference tracking policy (`1d45aabff01323bd5fc0c79737687e185fc0f9cb`): opt-in uniforme para cópia direta, literal, extração de subarray com referências e inserção de subarray; três testes de regressão, incluindo preservação de cópias sem referências. [Preflight](https://github.com/KaririCode-PHP/parser/actions/runs/46700790598). Não marcar concluído antes da homologação e merge. Preflight inicial falhou em PHP 8.4 (ordinaryAssignment cyclomatic 11 > 10); PHP 8.5 passou. Candidato substituído pela rodada agrupada abaixo, sem relaxar budget.
  - Em andamento: rodada agrupada P0-MUTATION (`1161bd2c04126c28a3eadb2a2ce6993d7bcf82c9`), inclui PhpHeapTransfer com extração de copyTrackedArray, ArraySnapshot com rejeição de colisão de slot, NominalTypeResolver com validação integral de profundidade/largura e limite acumulado de 1024 visitas, NoDiscard com regressões de duplicidade e override de trait. [Preflight conjunto](https://github.com/KaririCode-PHP/parser/actions/runs/46701352210). Quatro novos testes adicionais aos três anteriores; sete arquivos alterados em relação à main. Não afirmar eliminação de mutantes ou fechar o item antes de evidência e merge. Preflight 46701352210: 1986 testes, 127023 assertions, uma falha de conformidade (três chamadas sem argumentos nomeados em NominalTypeResolver), corrigida no novo candidato `8c90537f55532c24894a14c62f3a2df52d50996d`. [Preflight conjunto](https://github.com/KaririCode-PHP/parser/actions/runs/46701909261). Novo Preflight 46701909261 aprovado nos dois hosts: 2029 testes/127565 assertions em PHP 8.4; PR #129 aberta, CI integral e merge pendentes.
  - [ ] Reproduzir contraexemplos e adicionar oráculos positivos/negativos e independentes; corrigir somente defeitos comprovados.
  - [ ] Classificar equivalentes com diff, reprodução e justificativa; não excluir mutantes para elevar MSI.
  - [ ] Manter 90/90 obrigatório; perseguir 95% como meta de evolução, não alteração unilateral do gate.

### P0-STABILITY — Mutation execution
- [ ] **P0-STABILITY** — Explicar falhas e diferenças da população.
  - Decisão explícita do mantenedor: retirar referência monolítica do CI normal, PR #140 atualizada em `34ae29fdb37a2d3143e5fd60dae79dca5f823897`. Único gate Infection rotineiro: seis shards, dois workers, histórico medido, limites e veredicto fail-closed preservados. Monolítico e paridade exclusivamente workflow_dispatch com mutation_pilot=true, sem dependência no veredicto de integração. Testes estáticos impedem retorno acidental da execução monolítica e preservam os gates. No run anterior [46723380064](https://github.com/KaririCode-PHP/parser/actions/runs/46723380064), distribuído e guard aprovados: 353,042s críticos, 1687,507 runner-s, 13317 mutantes, 12046 kills, MSI 91,537%, strict adapter 91,117%, cobertura 100%, 0 skipped/ignored/uncovered. Comparação monolítica de identidades/outcomes não estabelecida; certificação release integral permanece pendente. [CI atual](https://github.com/KaririCode-PHP/parser/actions/runs/46725451883), [preflight](https://github.com/KaririCode-PHP/parser/actions/runs/46725439155). Nenhum merge antecipado.
  - [PR #140](https://github.com/KaririCode-PHP/parser/pull/140), única PR aberta, substitui #139, head `81536670e865ea073aa8aeb547e1bc03ef0d320f` sobre a consolidação integral. Preflight das travas 46722487883 passou nos três hosts. Última revisão altera apenas workflows, guard/tests e docs, com veredicto fail-closed, oráculo Zend obrigatório no CI normal e comparação normal de referência/shards na mesma execução sem segunda referência ou tracing. Paridade ausente impede retirada da referência; não é prova de equivalência. Benchmark completo 46718976191 aprovado, identidade igual, p50 351,456→307,687 ms, nikic 5.10 114,185 ms, quatro ganhos positivos. [CI 46723380064](https://github.com/KaririCode-PHP/parser/actions/runs/46723380064) in_progress; [Preflight 46723234956](https://github.com/KaririCode-PHP/parser/actions/runs/46723234956) in_progress. PR aberta para aprovação, não merge; proteção efetiva de required checks precisa de verificação administrativa.
  - PR #139 encerrada sem merge por solicitação; todos os commits preservados. Piloto [46720500770](https://github.com/KaririCode-PHP/parser/actions/runs/46720500770) aprovado no SHA 45e24b9: seis shards, 365,440 s críticos, 1438,546 s agregados, 13317 mutantes, 12045 eliminados por testes (90,45%), 1127 escapados, 92 erros, 51 timeouts, dois skips, MSI normal 91,53586%, strict do adaptador 91,15284%, cobertura 100%, todos exits zero. Referência not_compared; não confundir com paridade. Branch corretiva `preflight/p0-mutation-guardrails` head `cf59ed1b2db1f3aceaa81e6a617f7cc8b4997761` sobre toda a consolidação; CI normal passa a exigir seis shards com dois workers e histórico medido, execução crítica <=600s, agregada <=2400s, MSI e covered MSI normal/strict >=90%, cobertura 100%, zero ignored/uncovered, kill rate real >=90% do total, plano completo/sem sobreposição, identidade SHA/run/config/Infection e artefatos reconciliados. Testes negativos e travas estáticas antes de executar shards. Excluído preflight duplicado da branch de qualificação. [Mutation runtime pilot 46722487883](https://github.com/KaririCode-PHP/parser/actions/runs/46722487883) pending. O gate monolítico permanece temporariamente em paralelo, sem nova PR antes da homologação. Para substituí-lo: reconciliar IDs e outcomes de mesma revisão, inclusive skipped, investigar divergências, validar required checks efetivos. Nenhum threshold original relaxado; orçamento novo não garante tempo total de CI.
  - Guardrail de desempenho Infection na consolidação #139: auditoria dos blobs confirma CI, infection.json5, devkit.php, mutation-runtime-pilot e mutation-orchestration idênticos à main 4652de3. O piloto de seis runners com measured_process_runtime (333,628 s críticos; 1473,523 s agregados; 12754 mutantes; referência not_compared) não deve ser abandonado nem substituir a aceitação monolítica sem paridade. Branch `diagnostic/mutation-efficiency-p0-pr139` criada no SHA exato `45e24b95603c77b87c06cba0d96ef8fbd0c3ac08`, sem alterar o head da PR, para repetir o piloto sem baseline adicional, trace=false, seis shards x dois workers, histórico medido obrigatório. [Mutation runtime pilot 46720500770](https://github.com/KaririCode-PHP/parser/actions/runs/46720500770) in_progress. Comparar duração crítica, tempo agregado, população, resultados, p95 e custo; separar ganho do pipeline de ganho do parser. Manter CI obrigatório, timeout 5s, cobertura e MSI 90%, sem certificar equivalência ainda. Preflight consolidado 46718976172 aprovado nos três hosts; CI 46718990214 em Infection.
  - Comparação integral normal/strict iniciada no código consolidado: `bc85a4007ec1b0c9d492c203c5d6183c3aa75878` (mesma árvore de produção de b645484, diferença no workflow); [run 46714192803](https://github.com/KaririCode-PHP/parser/actions/runs/46714192803). Sem alteração de timeout, cobertura ou threshold. Não substitui CI na revisão de release e não resolve por si a identidade histórica ausente. Na consulta seguinte e nesta rodada: normal em execução, strict ainda não iniciado, sem pontuação disponível.
  - [x] DevKit compartilhado e correção de contagem streaming; PRs #122–123.
  - [x] Piloto independente e redução de acionamentos redundantes; PR #124.
  - [ ] Reproduzir mutante ausente LogicalAndAllSubExprNegation (identidade acima).
  - Em andamento: workflow diagnóstico de repetibilidade focado em ConstantExpressionRules.php, duas execuções na mesma revisão/runner/configuração, comparação de identidades nativas e normalizadas, status e presença do ID histórico. Candidato `13e17001e99fcda5893e423198cde73fdef8b8cc`; [execução](https://github.com/KaririCode-PHP/parser/actions/runs/46702856759). Resultado ainda pendente; não extrapolar para população integral. Execução 46702856759 falhou antes da mutação: devkit.lock inexistente; corrigidos hashes para composer.lock e .kcode/composer.lock. Novo candidato `66b6f9ed922b9825332dc7da77829c3ef2b641f7`; [diagnóstico](https://github.com/KaririCode-PHP/parser/actions/runs/46704768540). Novo diagnóstico 46704768540 aprovado: 122/122 mutantes em cada execução, populações nativa/normalizada e outcomes idênticos. ID histórico ausente nos dois; causa original não resolvida. PR #130 aberta.
  - [ ] Classificar transições error/timeout/skipped/killed e corrigir causas comprovadas.
  - [ ] Reconciliar população e resultados em execuções controladas; não confundir diagnóstico e gate.
  - [ ] Comparar 4/6/8 runners somente se necessário; medir caminho crítico, runner-seconds e overhead.
  - [ ] Certificar strict 5s na revisão-alvo, sem reduzir cobertura, timeout ou threshold.

### P0-AST — Integridade estrutural
- [ ] **P0-AST** — Cobrir todos os NodeKinds.
  - [ ] Executar census; confirmar representação alternativa ou fixtures para cada espécie.
  - Em andamento: cinco fixtures modernas no census, coleta e validação do JSON de observações e representações alternativas no Preflight sobre src, e regressões de contenção de spans de cinco fontes PHP 8.5. Candidato `8c90537f55532c24894a14c62f3a2df52d50996d`; pendência aberta até resultados, cobertura integral e merge. Resultado aprovado em 8c90537: 88/95 observados, sete alternativas verificadas, 266 fontes aceitas, zero rejeições e zero não resolvidos. PR #129 aberta; manter item pai pendente até demais critérios e merge.
  - [ ] Verificar spans, filhos, traversal, posições Unicode e imutabilidade.
  - [ ] Cobrir declarações, hooks, parâmetros, expressões e recuperação.
  - [ ] Validar round-trip estrutural no corpus e printer estrito; registrar divergências.

### P0-PHP85 — Conformidade atual
- [ ] **P0-PHP85** — Certificar gramática PHP 8.4/8.5.
  - [ ] Matriz de requisitos da migração e grammar Zend por versão.
  - [ ] Fechar diferenças de pipe, clone-with, void, constant expressions, NoDiscard e demais mudanças.
  - [ ] Corpus positivo/negativo e oráculos php -n -l / nikic; separar sintaxe e semântica.
  - Em andamento: reutilização integral dos casos ZendPhpVersionTest para validar sequência de targets 8.5 → 8.4 → 8.5 na mesma instância em ambos os hosts, sem substituir o lint Zend independente. Candidato `8c90537f55532c24894a14c62f3a2df52d50996d`. Não alegar conformidade integral. Preflight 46701909261 aprovado em ambos os hosts; PR #129, CI integral/merge pendentes.
  - [ ] Testar rejeição por target antigo e aceitar construtos suportados no target novo.
  - [ ] Documentar corpus, versões, limitações e divergências.

### P0-PHP86 — Evolução gramatical
- [ ] **P0-PHP86** — Implementar e certificar PHP 8.6.
  - [Oráculo de composição 46713638575](https://github.com/KaririCode-PHP/parser/actions/runs/46713638575) em `3dc45940afbe607ce1f79781099c9b9ccc7d6bfa`: 14 fixtures fixas, seis divergências runtime (trait sem ancestral, trait aninhada sem ancestral, constante privada de trait herdada, classe condicional true/false sem ancestral, anônima sem ancestral). Candidato `4514013127e7c0340f6d72093fcb2ffaa9203736` resolve composição fechada e declarações aninhadas, mantém ambiguidade/nomes condicionais/externos conservadores; 14 fixtures transformadas em contrato e diferencial. [Preflight 46714088996](https://github.com/KaririCode-PHP/parser/actions/runs/46714088996): Zend 8.6 e PHP 8.5 aprovados; PHP 8.4 falhou na formatação de script diagnóstico. Commit `2e8cd663c48a3a9cdb1aa4133db7d51dd87f1890` aplica diff do formatter; [preflight 46715351025](https://github.com/KaririCode-PHP/parser/actions/runs/46715351025) aprovado em 8.4/8.5/Zend 8.6. PR [#136](https://github.com/KaririCode-PHP/parser/pull/136) aberta sobre #132. CI integral e merge pendentes; composição ambígua permanece conservadora.
  - Oráculo PFA `e6335835852eda5ca2fa2581f6f85a3f7d13668a`, [46715547383](https://github.com/KaririCode-PHP/parser/actions/runs/46715547383): 24 casos; três divergências sintáticas (rest trailing comma, FCC trailing comma, grouped nullsafe method receiver) e quatro runtime (callable não invocável, parâmetro desconhecido, excesso/falta de argumentos). Candidato `e5a6fdb5059813c26a5f5c9289305aae6ae233b1` implementa rest final com vírgula, marca FCC para gate 8.6, separa agrupamento de callable e receiver nullsafe, checkpoint na busca do receiver, seis novos fixtures de lint e oráculo comparativo de versões. [Preflight 46716012926](https://github.com/KaririCode-PHP/parser/actions/runs/46716012926) in_progress; [PFA version boundary oracle 46716013067](https://github.com/KaririCode-PHP/parser/actions/runs/46716013067) completed. Oráculo de fronteiras [46716013067](https://github.com/KaririCode-PHP/parser/actions/runs/46716013067) e preflight [46716012926](https://github.com/KaririCode-PHP/parser/actions/runs/46716012926) aprovados em PHP 8.4/8.5/8.6. PR [#137](https://github.com/KaririCode-PHP/parser/pull/137) aberta sobre #136. CI integral e merge pendentes.
  - Assinaturas PFA: candidato `478cd160ed50843808a9a8e6aefdf193e7cefc5e`, corrigido para evitar alocação quadrática da faixa de parâmetros obrigatórios em `d58dddfec6936ea0ebc97e215302fa5c47b41508`. PartialSignatureRules resolve funções incondicionais únicas do mesmo arquivo por namespace/alias, PartialSignatureLayout mapeia argumentos e placeholders, alerta nome desconhecido, colisão, excesso e falta de obrigatórios, respeita opcionais/variádicos. Aviso TYPE_MISMATCH, não erro sintático; targets externos/dinâmicos/condicionais/métodos desconhecidos não inferidos. 12 fixtures compartilhadas e cinco contratos conservadores. [Preflight 46716689266](https://github.com/KaririCode-PHP/parser/actions/runs/46716689266): Zend 8.6 e oráculo runtime aprovados, hosts 8.4/8.5 aprovados. PR [#138](https://github.com/KaririCode-PHP/parser/pull/138) aberta sobre #137; CI integral e integração pendentes. Nenhum gate relaxado.
  - Referência/variádicos/métodos: `fade30629e7bb6d23b6eddfb6ac514458d2ac6eb`, [oráculo 46716777011](https://github.com/KaririCode-PHP/parser/actions/runs/46716777011) iniciado com 17 casos fixos de captura de literal/variável/expressão por referência, placeholder/rest, nomes variádicos, métodos estáticos/instância/herança/magic. Oráculo aprovado como diagnóstico: literal/expressão aritmética capturada por referência e placeholder nomeado desconhecido/variádico falham em runtime; variável/placeholder por referência aceitos; método herdado tem assinatura verificável, magic dispatch deve permanecer conservador.
  - Candidato `40781d3d5e567dcaf50533b081dff9837b5fa6d3` implementa avisos de captura por referência para literal/binary, proíbe placeholder nomeado desconhecido/variádico e resolve método público estático explícito ou instância nova de classe conhecida, ancestralidade limitada a 256 e checkpoints; não inferir dispatch por variável, self/parent/static ou traits desconhecidas. Acrescenta 16 fixtures runtime aos 12 anteriores. [Preflight 46717249685](https://github.com/KaririCode-PHP/parser/actions/runs/46717249685): Zend 8.6 aprovado; PHP 8.5 2145 testes, 128312 assertions, uma falha em argumentos nomeados da regra arquitetural (PartialSignatureLayout:90). Correção `f5d09de8b99e58ade44c132d54b1f9f0040a6668` nomeia argumentos sem alteração de gate. [Preflight 46717445818](https://github.com/KaririCode-PHP/parser/actions/runs/46717445818) in_progress. Homologação final pendente. Próximo: indexação eficiente de assinaturas, resolução dinâmica conservadora e inferência de closure sem supor ausência de efeitos de captura. Não declarar conformidade semântica integral.
  - [ ] Inventário oficial de novidades sintáticas e semânticas; não limitar a PFA.
  - Em andamento: inventário inicial normativo PHP 8.6 (PFA, readonly defaults, enum __debugInfo, Override em constantes, escrita em objetos constantes, WeakMap, foreach COW, magic access, builtins) em docs/quality/php86-readiness.md e 11 fixtures fixas de lint Zend 8.6, comparadas ao target existente Php85. Candidato `66b6f9ed922b9825332dc7da77829c3ef2b641f7`; [diagnóstico](https://github.com/KaririCode-PHP/parser/actions/runs/46704777989). Não expõe Php86 nem implementa PFA ainda; inventário completo e extensão gramatical pendentes. Oráculo 46704777989 aprovado em Zend 8.6.0: três casos PFA rejeitados por Php85, defaults readonly aceitos indevidamente por Php85 e Override ausente aceito. Novo candidato introduz Php86 parcial (padrão continua Php85), AST distinta de PFA e placeholder, parser de argumentos e printer, gate de readonly defaults para 8.4/8.5, NoDiscard mantido em 8.6, fixtures de round-trip e rejeição. Base PR #129; commit 722dab5d330dac934b73386c07badd1b83c09096; [Preflight](https://github.com/KaririCode-PHP/parser/actions/runs/46705855519). Não declarar conformidade completa: restrições adicionais, semântica, revisão Zend específica da nova implementação e merge ainda pendentes.
  - Remediação do preflight 46705855519 (falha em complexidade PHP 8.4: construtor 6 > 4; PHP 8.5: 2042 testes, 127875 assertions, 1 falha no corpus estrutural dos dois novos nós). Commit `160dcd2f94a6adeeba576b428a69bb7d70d3196c` na branch `preflight/p0-php86-pfa`: agrupa metadados de acesso sem ocultar filhos estruturais, reduz construtor a quatro parâmetros e inclui fixtures PFA de função, método dinâmico e método estático no corpus com target Php86. Preflight [46706414296](https://github.com/KaririCode-PHP/parser/actions/runs/46706414296) concluído com sucesso nos hosts 8.4 e 8.5 no SHA exato. [PR #131](https://github.com/KaririCode-PHP/parser/pull/131) aberta; depende da integração de #129, CI integral e merge. Nenhum gate relaxado, nenhum item-pai marcado concluído.
  - [ ] Target Php86 e metadata com feature gates, apenas junto dos contratos de suporte.
  - [ ] PFA: placeholders, argumentos nomeados/opcionais/variádicos, precedência, AST e printer conforme especificação.
  - [ ] Próximo grupo imediato: Override em constantes/cases de enums com resolução lexical e ancestralidade conservadora; restrições residuais de PFA com fixtures positivas/negativas; conformidade semântica e diferencial Zend 8.6 no novo target. Preservar Php85 como padrão.
  - [ ] Atualizar lexer, gramática, validação, builtins/diagnósticos pertinentes e fixtures.
  - Candidato `031fcf1b97ad17c8ef2597349ba0495edf7c2f4f` sobre #131, branch `preflight/p0-php86-conformance`: Override em constantes/cases com namespace/imports e busca de ancestralidade local limitada, constantes privadas não satisfazem, ausência comprovada recebe diagnóstico, ancestralidade externa/ambígua/traits herdadas não resolvidas permanecem desconhecidas. Restrições PFA: cadeias nullsafe no receptor (não em argumentos independentes), corpus de 18 casos de lint e 13 contratos Override; job Zend 8.6 dedicado ao preflight. [Execução](https://github.com/KaririCode-PHP/parser/actions/runs/46707424861) pendente. Composição de traits, declarações condicionais/anônimas, validade de assinatura em runtime e oráculo diferencial integral permanecem abertos; nenhuma certificação ou alteração de thresholds.
  - Rodada de remediação: run 46707424861 PHP 8.5 aprovado; Zend 8.6 falhou por PHPUnit ausente em vendor/bin. Run 46707674145 confirmou Psalm 6.19.1 incompatível com host 8.6 e três violações de complexidade. Candidato `5e421e46d58f2acf4112d652581bf0c1337df3f0`: oráculo standalone com fixtures compartilhadas, manifesto JSON, validação de status e divergência; decompõe busca de ancestralidade sem alterar gates ou dependências. Run 46708053845: oráculo standalone executado, 17/18 casos coincidentes; enum sem constante herdada aceito pelo lint mas rejeitado estaticamente. Commit `87320bc2e35ada9825242c7f1e014e4f6bb7eb1a` separa os casos de enum para oráculo runtime de snippets fixos, mantendo a rejeição normativa. Run 46708270180 aprovou Zend 8.6 e PHP 8.5; PHP 8.4 falhou em PHPStan por retorno mixed do provider de fixtures. Commit `f663f1a797b816f4cd2f3fae0a78e736776d7184` tipa o provider sem relaxar análise. [Novo preflight 46708576438](https://github.com/KaririCode-PHP/parser/actions/runs/46708576438): Zend, PHP 8.5 e PHP 8.4 aprovados. PR [#132](https://github.com/KaririCode-PHP/parser/pull/132) aberta sobre #131; integração e CI integral pendentes. Composição de traits e declarações condicionais não concluídas.
  - [ ] Matriz CI PHP 8.6 e diferencial Zend; manter compatibilidade PHP 8.4/8.5.
  - [ ] Round-trip e testes negativos, sem declarar suporte completo antes dos oráculos.

### P0-ALGEBRA — Abstract domain certification
- [ ] **P0-ALGEBRA** — Verificar leis e soundness sob precondições.
  - [x] Matrizes finitas iniciais e correção open-key tail; PRs #89–91.
  - [ ] Idempotência, comutatividade, associatividade, ordem e monotonicidade de cada domínio.
  - [ ] Product/reduction, heap, aliases, escape, nested shapes e layouts de referências.
  - [ ] Partial joins, strong/weak updates, saturação e widening sob limites.
  - Em andamento: AbstractDomainSaturationContractsTest, quatro regressões de fronteira (1024/1025 raízes, arestas, alocações e células), idempotência, ordem, agrupamento e saturação absorvente. Candidato `13e17001e99fcda5893e423198cde73fdef8b8cc`; [Preflight](https://github.com/KaririCode-PHP/parser/actions/runs/46702849328). Sem mudança de produção ou limites. Preflight 46702849328 aprovado nos dois hosts (1983 testes/126931 assertions em PHP 8.4); integrado ao candidato 66b6f9ed922b9825332dc7da77829c3ef2b641f7, merge pendente.
  - [ ] Convergência e independência de ordem do solver; oráculos concretos PHP e contraexemplos.
  - [ ] Documentar leis válidas, hipóteses, rejeições e limitações; não alegar prova universal por amostra finita.

### P0-RESOURCE — Robustez e desempenho
- [ ] **P0-RESOURCE** — Certificar recursos e recuperação.
  - [x] Streaming, ResourceLimits, watchdogs e fuzzing isolado existentes.
  - [ ] Casos patológicos, progresso, memória, recursion, budgets compartilhados e cancelamento.
  - Em andamento: testes determinísticos de saturação de EscapeState, PointsToState e AbstractHeap no mesmo candidato `13e17001e99fcda5893e423198cde73fdef8b8cc`. Limites de recursos gerais, RSS e isolamento permanecem em aberto.
  - [ ] Testar chamadas nativas não preemptíveis e isolamento de passes externos.
  - [ ] Medir RSS, throughput, p50/p95/p99 e escalabilidade com corpus fixo.
  - Em andamento: benchmark isolado KaririCode/nikic sobre corpus src com digest idêntico, 20 amostras, RSS, throughput e percentis por passagem; streaming history/window/parse e semantic-performance no mesmo runner. [Diagnóstico](https://github.com/KaririCode-PHP/parser/actions/runs/46704777989). p99 com 20 amostras é máximo observado, não estimativa robusta. Não é gate ou evidência de superioridade. Diagnóstico 46704777989 aprovado: 266/266 aceitos em ambos, PHP 8.4.28, p50 677,069 vs 270,314 ms, RSS 59932672 vs 64499712 bytes; tokens history/window idênticos (50001), buffer máximo 50001 vs 1. PR #130 aberta; benchmark não prova superioridade geral.
  - [ ] P0-PERFORMANCE: localizar gargalos frente ao nikic com profiling separado de lexer, parser, alocação AST, cursor e passes opcionais; validar modos equivalentes e cache; medir antes/depois com corpus e digests fixos, sem regressão de semântica ou memória. Prioridade do próximo grupo junto a PHP86 e evidências de release.
  - Profiling diagnóstico `e784cec7475e7940388e54297b339be2d7cd089b` sobre #130: [run 46707851767](https://github.com/KaririCode-PHP/parser/actions/runs/46707851767), processos isolados lexer/cursor/syntax/semantic/warm-cache/nikic, 20 amostras, digest, p50/p95, RSS, tempos por passe e residual; callgraph Xdebug separado aprovado, sem confundir tempos instrumentados com latência. Ambos os jobs aprovados: p50 syntax 654,917 ms, nikic 265,798 ms, lexer isolado 313,396 ms, lexer/cursor 407,161 ms, semantic 796,852 ms, warm-cache 0,387 ms (RSS 88.576.000 bytes, cache pré-aquecido dimensionado ao corpus, não comparável a parsing frio). Passes Lex 366,536 ms, Parse 279,019 ms, residual 9,175 ms; Bind 25,468 ms, TypeCheck 111,401 ms no modo semântico. Priorizar Lexer e TokenCursor; identificar métodos via callgraph ainda pendente. Artefato bruto 15519226871 tem 107.510.221 bytes compactados; candidato `031eaf1a1fc52a064c91c1298f0a9bf767e2a95e` agrega custos exclusivos e chamadas por função em JSON no runner, evitando transferir o arquivo bruto para análise. [Run 46708657248](https://github.com/KaririCode-PHP/parser/actions/runs/46708657248) falhou no agregador por nome do evento temporal Xdebug, fases aprovadas. Commit `f216c6e8aa667c9d8eb3e3e1780689d0bc1d1295` aceita unidade no nome Time_(10ns) e inclui fixture de custos exclusivos. Custos Xdebug não representam latência real. Candidato de produção separado `75c30e4dbe5f33a8ba7b407ad4085f0c2d8cf3db` (branch preflight/p0-lexer-fastpath) usa strspn para nomes/variáveis sem budget, preservando laços e checkpoints com budget; 768 comparações de byte e casos longos; [A/B 46709338352](https://github.com/KaririCode-PHP/parser/actions/runs/46709338352) alternado sobre corpus congelado, digest integral dos tokens/spans/diagnósticos/AST, p50 e RSS, [preflight 46709338138](https://github.com/KaririCode-PHP/parser/actions/runs/46709338138). A/B 46709338352 aprovado (266 arquivos, digest f193c0bd…; lexer 198,881→162,673 ms -18,21%; syntax 410,207→375,374 ms -8,49%, RSS comparável). Preflight falhou em named arguments e contagem obsoleta de exceções PHPStan. Commit dbe39e48 corrigiu argumentos e reduziu contagem de 4 para 3, A/B [46709719551](https://github.com/KaririCode-PHP/parser/actions/runs/46709719551) aprovado (lexer -16,10%; syntax -7,24%, corpus congelado próprio); PHP 8.5 aprovado, PHP 8.4 falhou em complexidade 11>10 da rotina bounded. Commit `820e2626681b6bb1bd60c4ca2288ff8561136110` extrai classificação sem relaxar limite, [preflight 46709967258](https://github.com/KaririCode-PHP/parser/actions/runs/46709967258) e [A/B 46709967256](https://github.com/KaririCode-PHP/parser/actions/runs/46709967256) aprovados. No SHA exato 820e262: lexer 197,390→162,957 ms (-17,44%); syntax 410,404→374,062 ms (-8,86%), identidade 266 arquivos digest 4e4869bd…, RSS comparável. PR [#133](https://github.com/KaririCode-PHP/parser/pull/133) aberta sobre #130; CI integral e integração pendentes. Callgraph [46709444283](https://github.com/KaririCode-PHP/parser/actions/runs/46709444283) aprovado: custos exclusivos instrumentados scanPhp 15,36%, scanIdentifierOrKeyword 8,17%, timedTokens 7,86%, peek 6,53%, consume 4,43%, fillTo 4,22%, tok 4,16%, scanOperatorOrDelimiter 3,29%. Não equivalem a percentuais de latência de produção.
  - Segundo candidato `d0eab299ceccac02bef5803cc51d28e62348479d` branch preflight/p0-lexer-trivia: batch whitespace com posição LF/CRLF preservada, comentários via strcspn com parada antes de LF/?>, mantém budget e testes de equivalência; A/B incremental vs 820e262 [46710017964](https://github.com/KaririCode-PHP/parser/actions/runs/46710017964), [preflight 46710017942](https://github.com/KaririCode-PHP/parser/actions/runs/46710017942) aprovados quanto a equivalência e preflight, mas ganho lexical de somente 0,31% (162,337→161,836 ms) e regressão sintática observada de 1,68% (373,588→379,862 ms). Candidato trivia não incorporado por falta de benefício material; nenhuma PR aberta para ele.
  - Candidatos independentes sobre 820e262: `4c40ba035495a0dca2d4fdf781cd41c9162b2eb2` acumula tempo léxico em nanossegundos sem chamada/conversão por token, preserva tempos separados Lex/Parse e cache; `c95fa9226c82119a01152b3753c026fddc87d119` evita fillTo quando alvo já pertence ao intervalo produzido, preserva checkpoints, sentinel, marks e lazy stream. Testes de contrato e A/B alternado de uma classe por vez com corpus congelado e digest integral. [Parser hotpath A/B benchmark 46710487742](https://github.com/KaririCode-PHP/parser/actions/runs/46710487742) in_progress; [Preflight 46710487186](https://github.com/KaririCode-PHP/parser/actions/runs/46710487186) in_progress; [Preflight 46710506875](https://github.com/KaririCode-PHP/parser/actions/runs/46710506875) in_progress; [Parser hotpath A/B benchmark 46710506691](https://github.com/KaririCode-PHP/parser/actions/runs/46710506691) in_progress. Preflights PHP 8.4/8.5 de ambos aprovados, A/B estrutural aprovado. Timing 375,259→370,716 ms (-1,21%); peek 487,274→482,959 ms (-0,89%). Benefícios pequenos, candidatos mantidos fora da integração até repetição no mesmo corpus e runner. Novo candidato independente `73ce949f347dda183604f6946f2a9cb131becf76` (preflight/p0-cursor-history) especializa releaseHistory para avanço unitário sem marks, preserva caminho geral, testes de janela, nested marks, commit/restore e EOF. Experimento balanceado de 4 rodadas × 4 modos (baseline/timing/peek/history), 10 amostras por modo/rodada, corpus congelado no SHA 820e262, identidade integral e ganhos pareados, p95/RSS por rodada. [Preflight 46710884442](https://github.com/KaririCode-PHP/parser/actions/runs/46710884442) in_progress; [Parser hotpath repeatability 46710884905](https://github.com/KaririCode-PHP/parser/actions/runs/46710884905) in_progress. Preflight 46710884442 aprovado PHP 8.4/8.5; repetibilidade 46710884905 aprovada: 266 arquivos, digest 3f4684a…, timing mediana pareada 1,99% (3/4), peek 1,45% (4/4), history 1,70% (3/4). PR [#134](https://github.com/KaririCode-PHP/parser/pull/134) aberta sobre #133 para peek, ganho pequeno mas consistente; timing/history mantidos fora da integração por variabilidade. CI integral pendente; sem alteração de thresholds.
  - Candidato independente `a92a364fe99e8b6e2f7369869fef238edc076828` sobre 820e262 (preflight/p0-position-sharing): reutiliza Position readonly do fim anterior quando offset/linha/coluna coincidem; limpa referência entre streams/fragments; mantém Span/Token e AST. A/B [46711298173](https://github.com/KaririCode-PHP/parser/actions/runs/46711298173) e [preflight 46711297897](https://github.com/KaririCode-PHP/parser/actions/runs/46711297897) em execução. Digest específico preserva classe, campos, ordem e identidade dos objetos exceto alias de Position, comparados por valores; serialização bruta pode mudar por compartilhamento, risco explicitamente pendente de aceitação. Testes de adjacência, coordenadas UTF-8/LF e isolamento de streams. A/B aprovado em valores, mas lexer 163,127→169,537 ms (+3,93%) e syntax 371,002→380,275 ms (+2,50%), RSS sem ganho material; PHP 8.5 aprovado, PHPStan 8.4 rejeitou comparação não estrita em teste. Candidato descartado; não modificar identidade referencial de Position.
  - Candidato independente `2fb22adc6ce48cf7fbe39125c16e3efaefccd2e1` (preflight/p0-operator-map) usa mapas constantes de 9 operadores triplos e 26 duplos com maior lexema primeiro, preserva match simples e contextos especiais; 105 combinações com EOF/sufixos e casos de prefixo, digest integral, corpus congelado 820e262; reduz contagem de exceções PHPStan de 3 para 2 (a validar). [Lexer compound operator A/B 46712264250](https://github.com/KaririCode-PHP/parser/actions/runs/46712264250) in_progress; [Preflight 46712263728](https://github.com/KaririCode-PHP/parser/actions/runs/46712263728) in_progress. A/B 46712264250 aprovado: lexer 203,442→173,367 ms (-14,78%), syntax 431,583→396,353 ms (-8,16%), RSS comparável, 266 arquivos digest b644c79…, PHP 8.5 aprovado; PHP 8.4 rejeitou exceção de complexidade obsoleta. Commit `f1e44987c549adfb9b91048412d588e3ff6ff31c` remove entrada do baseline, A/B [46712560789](https://github.com/KaririCode-PHP/parser/actions/runs/46712560789) aprovado, [preflight 46712560642](https://github.com/KaririCode-PHP/parser/actions/runs/46712560642) aprovado PHP 8.4/8.5. A/B final 46712560789: lexer -12,94%, syntax -6,48%, digest 6c88ea8…; incorporado ao candidato consolidado, não por PR duplicada.
  - Pratt candidato `a041c043fa565f41bb034760ebeeec19813cc448` (preflight/p0-pratt-binding-power): pré-calcula right binding power na mesma tabela de precedência, teste de relação associativa para todos TokenKind, A/B [46712643403](https://github.com/KaririCode-PHP/parser/actions/runs/46712643403), [preflight 46712642867](https://github.com/KaririCode-PHP/parser/actions/runs/46712642867) aprovado PHP 8.4/8.5, A/B -0,97% syntax (371,030→367,445 ms), identidade aprovada; ganho pequeno.
  - Diagnóstico AST `e045349782a1d5a962f7becfda0bcd6ca5fdd737` (diagnostic/p0-ast-allocations): censo de objetos alcançáveis por classe/identidade, referências, delta de memória do parse, dois processos e estabilidade de contagens, corpus e revisão. Não confundir retenção com eventos totais de alocação. [AST retained object census 46712731673](https://github.com/KaririCode-PHP/parser/actions/runs/46712731673) aprovado em dois processos: 227474 objetos, 94775 Position, 65244 Span; 70,35% de objetos (não de bytes). Nenhum threshold relaxado.
  - Span reuse candidato `54ae61b80e4f53313528a987b3edd1cc30dad26d`: [preflight 46713291875](https://github.com/KaririCode-PHP/parser/actions/runs/46713291875) e [A/B 46713292015](https://github.com/KaririCode-PHP/parser/actions/runs/46713292015) aprovados; valores e identidade não-Span iguais, 65244→64600 spans (-644, -0,99%), syntax 527,292→527,397 ms (+0,02%), RSS praticamente igual. Rejeitado: ganho de alocação retida pequeno e mudança de identidade não justificada.
  - Pratt loop + right power `54b241c39a0c674390bbefd77ea547363d0d49c9`: [preflight 46713368602](https://github.com/KaririCode-PHP/parser/actions/runs/46713368602) e [A/B 46713368865](https://github.com/KaririCode-PHP/parser/actions/runs/46713368865) aprovados; -0,50% syntax, rodadas -0,56%, +0,86%, +1,19%, +0,71% (redução). Não incorporar por ganho pequeno/instável.
  - Consolidação `b64548407bcc18aeedd7443799ebbddb7891cebe` sobre #134, [PR #135](https://github.com/KaririCode-PHP/parser/pull/135), [preflight 46713125479](https://github.com/KaririCode-PHP/parser/actions/runs/46713125479) e [A/B consolidado 46713125727](https://github.com/KaririCode-PHP/parser/actions/runs/46713125727) aprovados. Corpus congelado no baseline 031eaf1, 266 arquivos, identidade integral d4813ba…; 3 rodadas × 20 amostras por modo, redução pareada mediana lexer 28,01%, cursor 23,94%, syntax 15,38%, semantic 12,16%; p50 syntax 408,043→346,346 ms, nikic 159,954 ms (2,165x latência), RSS mediana candidate 60.203.008 bytes vs nikic 64.565.248. Ganhos observados neste corpus, não garantia universal. CI integral e integração pendentes; nenhum item pai encerrado. Próximo: comparar normal/strict, resolver divergências semânticas e reunir evidência de release.
  - [ ] Fixar critérios reprodutíveis de regressão sem transformar ruído em gate.

### P0-RELEASE — Aceitação final
- [ ] **P0-RELEASE** — Fechar formalmente o P0.
  - [ ] Validar todos os itens P0 na revisão de release e executar certificador P0.
  - [ ] Required Status Checks bloqueantes, proteção de main e revisão independente G3.
  - Auditoria 2026-12-01: main em `4652de33285b50ed08a01013cd2a30ac557cae9e`, API retorna protected=true, classic required_status_checks enforcement_level=off e contexts/checks vazios. Endpoint completo /protection retorna 403; regras efetivas de rulesets não verificáveis com integração atual. Não inferir ausência de proteção ou certificar required checks sem evidência administrativa. CI #133 [46710371376](https://github.com/KaririCode-PHP/parser/actions/runs/46710371376) aprovado, #132/#134/#135 em execução na consulta. Sem alteração de configuração ou merge.
  - [ ] Verificar versão publicada do registro de códigos de kariricode/exception.
  - [ ] Atualizar QD/ledger somente com evidências válidas; registrar riscos e pendências.
  - [ ] CI integral, security, SBOM e release checklist no SHA exato.
  - [ ] Aprovação final e release; sem PASS antecipado.

### Revisão consolidada — 2026-12-01

- [ ] PR única [#139](https://github.com/KaririCode-PHP/parser/pull/139), head `7e572c128b06ee5e453167e0579971a53134f90d`, base main `4652de33285b50ed08a01013cd2a30ac557cae9e`. Integra #125–138 e candidato de métodos/referências, 75 arquivos alterados e 36 commits à frente da main (compare exato), incluindo pesquisa e correções de auditoria; duas sobreposições resolvidas pela cadeia PHP86. PR em draft, manter anteriores como referência até validação e merge. Psalm 46717445818 falhou em offset possivelmente vazio; corrigido com array_key_last, índice de métodos por classe e append de namespaces sem recópia de prefixo. Agregador Xdebug validado restaurado. PHP86 readiness corrigido. [Roadmap de pesquisa](https://github.com/KaririCode-PHP/parser/blob/preflight/p0-consolidated-review/docs/quality/performance-research-roadmap.md) com Mago, ext-ast, nikic 5.10.0, literatura de 2019/2026, propostas de tokenização nativa, buffer compacto, instrumentação, arena AST, índices semânticos, incremental e backend nativo opcional. Novo benchmark de checkouts completos, corpus fixo, versões e lock, p50/p95/p99/RSS, 4 ordens balanceadas e identidade observada. [CI 46718815759](https://github.com/KaririCode-PHP/parser/actions/runs/46718815759) in_progress; [Exact revision parser competition baseline 46718756535](https://github.com/KaririCode-PHP/parser/actions/runs/46718756535) in_progress; [Preflight 46718756278](https://github.com/KaririCode-PHP/parser/actions/runs/46718756278) in_progress. Resultados e CI exato pendentes; não transferir aprovação de revisão anterior. O workflow histórico de mutação 46714192803 avançou para strict; ainda não há evidência final para a árvore integrada. Primeira execução da PR: PHP 8.5 e Zend 8.6 aprovados; novo benchmark 46718756535 falhou por instanciar ParseConfig no processo isolado do nikic. Corrigido no head `45e24b95603c77b87c06cba0d96ef8fbd0c3ac08` (config apenas no engine KaririCode). [CI 46718990214](https://github.com/KaririCode-PHP/parser/actions/runs/46718990214) pending; [Exact revision parser competition baseline 46718976191](https://github.com/KaririCode-PHP/parser/actions/runs/46718976191) in_progress; [Preflight 46718976172](https://github.com/KaririCode-PHP/parser/actions/runs/46718976172) in_progress. Head anterior não certifica o atual; aguardar gates exatos e benchmark. Sem merge, sem alteração de thresholds.

## 6. P1 — Maturidade funcional e competitiva

- [ ] **P1-BENCHMARK** — Harness comparativo reproduzível com nikic, Zend/php-ast, Tree-sitter e parser tolerante onde aplicável. Corpus, versões, modo de execução, métricas, memória e interpretação documentados. Iniciar a base de medição durante P0-RESOURCE.
  - Em andamento: primeiro harness KaririCode/nikic, dois processos isolados, mesmo corpus/aceitação e versão, 20 amostras; `66b6f9ed922b9825332dc7da77829c3ef2b641f7`. Zend, tree-sitter, escalabilidade, replicação e merge pendentes.
- [ ] **P1-INTEROP** — Adaptadores bidirecionais nikic com mapeamento de nós, spans, casos não representáveis e testes de round-trip.
- [ ] **P1-PRINTER** — Format-preserving printer após protótipo lossless CST; alterações localizadas sem reformatação fora da região.
- [ ] **P1-SCOPE** — Scope Graph e resolução lexical unificada, namespaces, aliases, closures, classes anônimas, traits/enums, shadowing e declarações condicionais.
- [ ] **P1-CFG** — CFG de expressões, short-circuit, efeitos, exceções, goto e labels; preservar ordem de avaliação.
- [ ] **P1-DOM** — Dominadores, pós-dominadores e dominance frontiers; entradas/saídas, inalcançáveis, ciclos e irreducibilidade.
- [ ] **P1-SSA** — SSA, phi e modelagem de memória compatível com aliases, referências e efeitos; depende de CFG e dominadores.
- [ ] **P1-SEMANTIC** — Integrar os domínios existentes, proof policy, budgets, diagnósticos, invalidação conservadora e API opt-in; não reconstruir o motor.
- [ ] **P1-INTERPROC** — Ampliar Call Graph, SCC, inferência de efeitos, especialização, resumos recursivos, exceções e dependências; convergência e unknown conservador.
- [ ] **P1-PROJECT** — Índice semântico entre arquivos e resolução de símbolos/dependências Composer; invalidar alterações e evitar autoload/execução de código analisado.
- [ ] **P1-COMPAT** — Matriz pública de versões-alvo, recursos, host runtime, interoperabilidade e limitações.
- [ ] **P1-API** — API pública estável, semver, guias, exemplos, extensão, contratos e migração.

## 7. P2 — Incrementalidade e ferramentas

- [ ] **P2-DOCUMENT** — Modelo versionado de documentos e edições, coordenadas byte/UTF-16, snapshots e validação de ranges.
- [ ] **P2-LEXER** — Lexer incremental, checkpoints lexicais, trivia e sincronização segura.
- [ ] **P2-CST** — CST lossless, tokens de erro/ausentes e reconstrução byte a byte. Prototipar antes de P1-PRINTER.
- [ ] **P2-GREEN** — Green Tree imutável, compartilhamento estrutural, identidade e largura dos nós.
- [ ] **P2-RED** — Red Tree contextualizada, pais/offsets sob demanda e travessia consistente.
- [ ] **P2-REPARSE** — Reparse local real, reutilização de subárvores e fallback seguro; igualdade com full parse após cada edição.
- [ ] **P2-INVALIDATION** — Invalidação semântica incremental, cache por dependências, revisão e snapshots.
- [ ] **P2-LSP** — Integração IDE/LSP além do bridge diagnóstico existente; versionamento, cancelamento e posições.
- [ ] **P2-REFACTOR** — Refatoração estrutural segura, provas de símbolos/referências e text edits mínimos.
- [ ] **P2-PERFORMANCE** — Benchmarks de latência de edição, memória, throughput, reutilização e escalabilidade.

## 8. Ordem de retomada e critérios

Ordem recomendada: P0-EVIDENCE → P0-MUTATION/P0-STABILITY → P0-AST → P0-PHP85 → P0-PHP86 → P0-ALGEBRA → P0-RESOURCE + base P1-BENCHMARK → P0-RELEASE. Depois, P1 e P2 respeitando dependências; protótipo P2-CST pode anteceder P1-PRINTER. A ordem é proposta, não autorização de refatoração ou mudança de gate.

| Dimensão | Aceitação |
|---|---|
| Conformidade | Nenhuma divergência inexplicada no corpus versionado suportado |
| AST | Todos os NodeKinds observados ou justificados; spans e filhos válidos |
| Round-trip | Equivalência estrutural no corpus aceito |
| Lossless | Reconstrução byte a byte de fontes não modificadas |
| Incremental | Igual ao parsing completo após cada edição; reutilização medida |
| Mutation | Gate 90/90 preservado; meta 95% sem exclusões oportunistas |
| Domínios | Leis e transferências verificadas sob precondições |
| Semântica | Nenhuma inferência sem sustentação; unknown conservador |
| Robustez | Sem travamentos não controlados no corpus adversarial |
| Desempenho | p50/p95/p99, throughput, RSS, custo e latência reproduzíveis |
| Release | CI integral e aceitação na revisão publicada |

## 9. Registro incremental de entregas

Adicionar uma linha por marco aprovado. Para trabalho parcial, registrar o que falta; não marcar o item-pai concluído.

| Data | ID | PR / SHA / execução | Resultado | Limitações / próxima etapa |
|---|---|---|---|---|
| 2026-12-01 | P0-STABILITY (parcial) | #122–124; 46678973850; 46689231946 | Infraestrutura homologada como diagnóstico | População e resultados ainda divergentes |
| 2026-12-01 | P0-EVIDENCE (parcial) | Revisão auditada 4652de3; branch de planejamento | Inventário e checklist preservados | Atualizar ledger/QD na main e verificar evidências atuais |

## 10. Documentos de origem

[README](../../README.md), [P0 acceptance ledger](p0-acceptance-ledger.md), [abstract-domain algebra](abstract-domain-algebra.md), [QD compliance](QD-V433-COMPLIANCE.md), [mutation orchestration](mutation-orchestration.md), [DevKit migration](devkit-migration.md), [certificador P0](../../tools/quality/p0-certification.py), [PRs integradas](https://github.com/KaririCode-PHP/parser/pulls?q=is%3Apr+is%3Amerged).

A auditoria de origem conferiu árvore, PRs, documentação, componentes centrais e evidências; não executou uma nova bateria integral nem auditou cada método. Este plano é temporário e deve ser atualizado conforme a implementação, sem alegações de certificação antecipada.


### Retomada após merge e limpeza — 2026-12-01

- PR [#140](https://github.com/KaririCode-PHP/parser/pull/140) merged em main `fb6f1637f3432786bc7fd5903f43f7eb4a869040`. [CI 46725451883](https://github.com/KaririCode-PHP/parser/actions/runs/46725451883): todos os gates obrigatórios aprovados; monolítico e paridade manual skipped. Sem certificação integral de paridade histórica.
- Limpeza [46727957692](https://github.com/KaririCode-PHP/parser/actions/runs/46727957692): 42 branches ancestrais da main removidas com lease SHA e ausência de PR aberta. Arquivamento das 14 branches experimentais antigas em tags archive/2026-12-01/* antes da remoção, [46728431292](https://github.com/KaririCode-PHP/parser/actions/runs/46728431292), aprovado. Listagem final verificada: main, planning/parser-evolution-checklist, diagnostic/perf-native-lexer. Planejamento e experimento ativo preservados.
- PERF-A/B: `8fd89cf34cddb4f7239d59d29d645ac62da690e8`, [run 46728266430](https://github.com/KaririCode-PHP/parser/actions/runs/46728266430) aprovado 8.4/8.5. 275 arquivos, 948915 bytes, 266 projeções exatas (inclui lexeme, tipo, posição e topologia serializada), nove fallback por interpolação, nenhuma divergência no corpus; fixtures adversariais: 8.4 7 iguais/6 unsupported/4 diferentes, 8.5 8/6/3. P50 8.4 custom 122.956624ms, native raw 8.579550ms, raw+compact 19.871608ms, hybrid 97.833615ms; 8.5 149.947627/10.789311/23.339301/121.315742ms respectivamente. Hybrid -20.43%/-19.09%, RSS +4.53/+4.70MB (process peaks, not allocation volume). Raw/compact include trivia and native IDs, not equivalent work. The eager native adapter is diagnostic only; do not promote until malformed/version/numeric/interpolation contracts and budget constraints are proven. Next: normalized compact kind/offset/length records and lazy materialization, compare exact token digest, then full parse A/B with fixed corpus and adversarial fixtures. No production changes and no additional PR.


### PERF-A/B/C — normalized records and full parser A/B

- `0c9fe05f91b61db2d2ad3578521f307e5ac5b95a`, [run 46730662315](https://github.com/KaririCode-PHP/parser/actions/runs/46730662315) approved PHP 8.4/8.5. Diagnostic-only normalized buffer: 12 bytes per record (kind index, offset, length), source retained once, coordinates reconstructed on demand; 1 MiB source cap. Normalizes host integer overflow and PHP 8.4 pipe splitting, rejects unterminated block comment and ambiguous numeric adjacency. 266/275 corpus files exact, nine unsupported; 1,217,700 record bytes for qualified files (excludes source/allocator/metadata). Adversarial fixtures 28: packed exact 16 on both, fallback 9/10 and mismatch 3/2 in PHP 8.4/8.5 (real cast, binary quoted literal, void cast on 8.4). Offline per-source SHA-256 qualification excludes every nonidentical or diagnostic-bearing input; this is not a deployable compatibility rule. Temporary runner-only parser injection preserves budgeted path. Full serialized AST and diagnostics identity including all 28 fixtures: `65db15545b5c2220d3eeb7b359492fe85f0e49b557d55208403748006e679bc8`, identical across modes and hosts. Three balanced rounds x10 samples per mode, 275 files, fixed 948915 bytes, no production changes.
  - PHP 8.4 p50 lex baseline/eager/packed 182.146829/135.186689/170.446348 ms; syntax 443.439061/375.386919/430.455908 ms. Median paired syntax reductions eager 15.35%, packed 3.42%; packed records-only 83.518129 ms, not equivalent work. Syntax RSS 67.09/71.23/69.45 MB.
  - PHP 8.5 p50 lex 123.645604/92.272636/115.378033 ms; syntax 338.347280/276.851830/339.293320 ms. Median paired syntax reductions eager 19.10%, packed 1.29% (one negative round); records-only 59.790838 ms. Syntax RSS 67.82/72.22/70.28 MB. Do not promote packed format on these results: unpack/coordinates/materialization costs erase gains. Eager is promising but increases RSS and is oracle-qualified only.
- `70ba18529bf0caf9bf08a50154c8d88c504a3f90` extends same diagnostic branch with lazy direct projection from native PhpToken objects, avoiding intermediate packed bytes and eager public Token array; exact token qualification independently checked, 4 balanced rounds, full AST identity and isolated processes. [run 46730918703](https://github.com/KaririCode-PHP/parser/actions/runs/46730918703) started. No change to main, Infection or quality gates. Next: use observed direct results to decide representation; resolve real/void casts, binary-prefix literal, interpolation and prove safe eligibility without offline oracle; add external/malformed/large corpus and resource constraints before any PR.


### PERF-A/B/C — direct lazy, independent selection and indexed cursor

- [46730918703](https://github.com/KaririCode-PHP/parser/actions/runs/46730918703), SHA `70ba18529bf0caf9bf08a50154c8d88c504a3f90`, both hosts approved; same exact AST/diagnostic identity 65db1554… across all oracle-qualified paths and fixtures. Four balanced rounds x10 samples. PHP8.4 parse p50 baseline/eager/packed/direct 379.735928/314.948478/363.797464/334.640198 ms; median paired reductions 17.14%/4.33%/11.80%. PHP8.5 636.214471/507.921321/599.461305/543.729813 ms; paired 20.27%/5.88%/14.59%. RSS direct below eager (8.4 69.26 vs 71.27 MB, 8.5 70.03 vs 71.66 MB). These measurements require offline qualification and cannot justify production selection. Packed path deprioritized.
- Independent guarded candidate `55fa47cabf19a4bdbf5e1d6e348f4eb5d1070ff9` derives lexical boundaries from local rules, preserves original lexer for uncertain states, source cap 1MiB, no budgeted native path. Handles interpolation aligned at native boundaries, binary prefixes, supported casts (including void), host overflow and operators; fallback for ambiguous cases. [46732046332](https://github.com/KaririCode-PHP/parser/actions/runs/46732046332) found five fuzz mismatches (native comment swallowing attribute opener after nullsafe arrow). Correction `97332d552c3fc2b8a2512ff8981ca670de4e99e0` rejects #[ classified as comment, catches native ParseError, adds 2 regression fixtures. [46732185918](https://github.com/KaririCode-PHP/parser/actions/runs/46732185918) passed both hosts: 543 corpus files (275 own + 268 nikic), 534 direct exact and 9 fallback; 30 fixtures 11 exact/19 fallback; 3000 unique fuzz cases per host, PHP8.4 699 exact/2301 fallback, PHP8.5 701/2299; zero mismatches; full syntax AST/diagnostic digest `b8b919c5fcd156f3f899b7323988b046d73561e85509defbc711686f4726f3b3`. Independent guard is slower: PHP8.4 syntax p50 323.210369→342.156829ms (+5.86%), PHP8.5 388.335373→414.393979ms (+6.71%), lex +38.59%/+34.42%; no promotion. Differential fuzz is evidence only, not a proof for arbitrary input. Fallback before publication prevents partial native stream contamination.
- Indexed cursor prototype `c21a83ec75f9412c01ee837169b9bd617986798c`, [46732468480](https://github.com/KaririCode-PHP/parser/actions/runs/46732468480) initiated. Compare baseline, eager generator, indexed retained, indexed forward-only with empty generator, independent guarded indexed. Runner-only modifications to parser and cursor; eliminate per-token hrtime in prebuilt path, measure pre-materialization separately, keep budgeted generator and exact AST/diagnostics. Four rounds x10, PHP8.4/8.5. Do not claim gain until actual results. Main and distributed mutation gates unchanged. Next: compare indexed gain; seek cheaper conservative native eligibility (avoid per-token duplicate scanner) or focus custom lexer/token cursor and semantic indexing, then compact AST. No additional production PR until measured end-to-end improvement with trustworthy contracts.

- Indexed experiment initial run 46732468480 correctly blocked on corpus digest after runner source instrumentation. Corrective SHA `4fec081235d96a7e3b356c02e19b1430d8f57ebc` freezes source inputs before instrumentation and uses identical corpus paths in qualification and timing. [Indexed cursor and phase timing feasibility 46732649094](https://github.com/KaririCode-PHP/parser/actions/runs/46732649094) in_progress. No indexed performance result yet; the identity guard was not relaxed.
