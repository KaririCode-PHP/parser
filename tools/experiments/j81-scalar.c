/* J.8.1 research variant: one internal scalar object per admitted token. */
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
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_kc_collect_scalar,0,3,IS_ARRAY,1)
    ZEND_ARG_TYPE_INFO(0,source,IS_STRING,0)
    ZEND_ARG_TYPE_INFO(0,cap,IS_LONG,0)
    ZEND_ARG_TYPE_INFO(0,kinds,IS_ARRAY,0)
ZEND_END_ARG_INFO()
PHP_FUNCTION(kc_research_collect_scalar) {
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
    zend_class_entry *token=lookup("KaririCode\\Parser\\ValueObject\\InternalScalarToken");
    zend_class_entry *kind=lookup("KaririCode\\Parser\\Enum\\TokenKind");
    if(EG(exception)||!token||!kind||!token->constructor||!(token->ce_flags&ZEND_ACC_FINAL)||!(kind->ce_flags&ZEND_ACC_ENUM)){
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
        zval args[8],t;
        ZVAL_OBJ_COPY(&args[0],cache[a[0]]);
        ZVAL_STRINGL(&args[1],ZSTR_VAL(source)+a[1],a[2]-a[1]);
        ZVAL_LONG(&args[2],a[3]);
        ZVAL_LONG(&args[3],a[4]);
        ZVAL_LONG(&args[4],a[1]);
        ZVAL_LONG(&args[5],a[5]);
        ZVAL_LONG(&args[6],a[6]);
        ZVAL_LONG(&args[7],a[2]);
        zend_result ok=construct(&t,token,8,args);
        zval_ptr_dtor(&args[0]);
        zval_ptr_dtor(&args[1]);
        if(ok!=SUCCESS)goto failed;
        add_next_index_zval(return_value,&t);
    }
    efree(records);return;
failed:
    efree(records);zval_ptr_dtor(return_value);ZVAL_NULL(return_value);
    if(EG(exception))RETURN_THROWS();
}
static const zend_function_entry functions[]={
    PHP_FE(kc_research_collect_scalar,arginfo_kc_collect_scalar)
    PHP_FE_END
};
zend_module_entry kc_scalar_module_entry={
    STANDARD_MODULE_HEADER,"kc_scalar_research",functions,NULL,NULL,NULL,NULL,NULL,
    "0.0.1",STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(kc_scalar)
