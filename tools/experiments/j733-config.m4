dnl Research-only optional extension. Build from the generated source directory.
PHP_ARG_ENABLE([kc-lexer-research], [whether to enable KaririCode lexer research],
  [AS_HELP_STRING([--enable-kc-lexer-research], [Enable the experimental lexer])], [no])
if test "$PHP_KC_LEXER_RESEARCH" != "no"; then
  PHP_NEW_EXTENSION([kc_lexer_research], [j73-extension.c j72-lexer.c], [$ext_shared],, [-DKC_COMPACT])
fi
