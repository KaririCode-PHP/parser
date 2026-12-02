/* Research-only Zend extension; use real constructors, not readonly slot writes. */
#include "php.h"
#include "Zend/zend_enum.h"
#include "Zend/zend_exceptions.h"
#include <stdint.h>
#include <string.h>
int32_t kc_lex(const char *,uint32_t,uint16_t *,uint32_t);
uint32_t kc_lexer_abi(void);
#include "kind-names.h"
static zend_class_entry *lookup(const char *name) {
    zend_string *s=zend_string_init(name,strlen(name),0);
    zend_class_entry *ce=zend_lookup_class(s);
    zend_string_release(s);
    return ce;
}
static zend_result construct(zval *out,zend_class_entry *ce,uint32_t n,zval *args) {
    zval ret;
    ZVAL_UNDEF(out);ZVAL_UNDEF(&ret);
    if(object_init_ex(out,ce)!=SUCCESS)return FAILURE;
    zend_call_known_instance_method(ce->constructor,Z_OBJ_P(out),&ret,n,args);
    if(!Z_ISUNDEF(ret))zval_ptr_dtor(&ret);
    if(EG(exception)){zval_ptr_dtor(out);ZVAL_UNDEF(out);return FAILURE;}
    return SUCCESS;
}
static zend_result position(zval *out,zend_class_entry *ce,uint16_t line,uint16_t col,uint16_t offset) {
    zval a[3];
    ZVAL_LONG(&a[0],line);ZVAL_LONG(&a[1],col);ZVAL_LONG(&a[2],offset);
    return construct(out,ce,3,a);
}
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_kc_collect,0,3,IS_ARRAY,1)
    ZEND_ARG_TYPE_INFO(0,source,IS_STRING,0)
    ZEND_ARG_TYPE_INFO(0,cap,IS_LONG,0)
    ZEND_ARG_TYPE_INFO(0,kinds,IS_ARRAY,0)
ZEND_END_ARG_INFO()
PHP_FUNCTION(kc_research_collect) {
    zend_string *source;zend_long cap;HashTable *kinds;
    ZEND_PARSE_PARAMETERS_START(3,3)
        Z_PARAM_STR(source)
        Z_PARAM_LONG(cap)
        Z_PARAM_ARRAY_HT(kinds)
    ZEND_PARSE_PARAMETERS_END();
    size_t len=ZSTR_LEN(source);
    if(len>65535||cap<1||cap>16384||kc_lexer_abi()!=0x4b430702u)RETURN_NULL();
    uint32_t bound=(uint32_t)cap;
    if(bound>len+1)bound=(uint32_t)len+1;
    uint16_t *records=safe_emalloc((size_t)bound*7,sizeof(uint16_t),0);
    int32_t n=kc_lex(ZSTR_VAL(source),(uint32_t)len,records,bound);
    if(n<=0||n>(int32_t)bound){efree(records);RETURN_NULL();}
    zend_class_entry *pos=lookup("KaririCode\\Parser\\ValueObject\\Position");
    zend_class_entry *span=lookup("KaririCode\\Parser\\ValueObject\\Span");
    zend_class_entry *token=lookup("KaririCode\\Parser\\ValueObject\\Token");
    zend_class_entry *kind=lookup("KaririCode\\Parser\\Enum\\TokenKind");
    if(EG(exception)||!pos||!span||!token||!kind||!pos->constructor||!span->constructor||!token->constructor||!(kind->ce_flags&ZEND_ACC_ENUM)){
        efree(records);if(EG(exception))RETURN_THROWS();RETURN_NULL();
    }
    if(zend_hash_num_elements(kinds)!=KC_KIND_COUNT){efree(records);RETURN_NULL();}
    /* Validate all records before creating any objects. The enum objects
       are owned by the caller's array for the lifetime of this call. */
    zend_object *cache[KC_KIND_COUNT]={0};
    uint32_t last=0;
    for(int32_t i=0;i<n;i++){
        const uint16_t *a=records+7u*(uint32_t)i;
        if(a[0]>=KC_KIND_COUNT||a[1]<last||a[2]<a[1]||a[2]>len||
            ((i==n-1)!=(a[0]==KC_EOF_ID))||a[3]==0||a[5]==0){
            efree(records);zend_throw_exception(NULL,"Invalid native record",0);RETURN_THROWS();
        }
        if(!cache[a[0]]){
            zval *v=zend_hash_index_find(kinds,a[0]);
            if(!v||Z_TYPE_P(v)!=IS_OBJECT||Z_OBJCE_P(v)!=kind){efree(records);RETURN_NULL();}
            zval *name=zend_enum_fetch_case_name(Z_OBJ_P(v));
            if(Z_TYPE_P(name)!=IS_STRING||!zend_string_equals_cstr(Z_STR_P(name),kc_kind_names[a[0]],strlen(kc_kind_names[a[0]]))){
                efree(records);RETURN_NULL();
            }
            cache[a[0]]=Z_OBJ_P(v);
        }
        last=a[2];
    }
    if(last!=len){efree(records);zend_throw_exception(NULL,"Incomplete native stream",0);RETURN_THROWS();}
    array_init_size(return_value,(uint32_t)n);
    for(int32_t i=0;i<n;i++){
        const uint16_t *a=records+7u*(uint32_t)i;
        zval points[2],sp,args[3],t;
        if(position(&points[0],pos,a[3],a[4],a[1])!=SUCCESS)goto failed;
        if(position(&points[1],pos,a[5],a[6],a[2])!=SUCCESS){zval_ptr_dtor(&points[0]);goto failed;}
        zend_result ok=construct(&sp,span,2,points);
        zval_ptr_dtor(&points[0]);zval_ptr_dtor(&points[1]);
        if(ok!=SUCCESS)goto failed;
        ZVAL_OBJ_COPY(&args[0],cache[a[0]]);
        ZVAL_STRINGL(&args[1],ZSTR_VAL(source)+a[1],a[2]-a[1]);
        ZVAL_COPY_VALUE(&args[2],&sp);
        ok=construct(&t,token,3,args);
        for(int j=0;j<3;j++)zval_ptr_dtor(&args[j]);
        if(ok!=SUCCESS)goto failed;
        add_next_index_zval(return_value,&t);
    }
    efree(records);return;
failed:
    efree(records);zval_ptr_dtor(return_value);ZVAL_NULL(return_value);
    if(EG(exception))RETURN_THROWS();
}
static const zend_function_entry functions[]={
    PHP_FE(kc_research_collect,arginfo_kc_collect)
    PHP_FE_END
};
zend_module_entry kc_lexer_module_entry={
    STANDARD_MODULE_HEADER,"kc_lexer_research",functions,NULL,NULL,NULL,NULL,NULL,
    "0.0.1",STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(kc_lexer)
