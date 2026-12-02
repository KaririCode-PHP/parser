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
/* Packed wire records are always little-endian, regardless of host. */
static uint16_t read16(const unsigned char *p) {
    return (uint16_t)((uint16_t)p[0]|((uint16_t)p[1]<<8));
}
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_buffer,0,2,IS_STRING,1)
    ZEND_ARG_TYPE_INFO(0,source,IS_STRING,0)
    ZEND_ARG_TYPE_INFO(0,cap,IS_LONG,0)
ZEND_END_ARG_INFO()
PHP_FUNCTION(kc_research_buffer) {
    zend_string *source;zend_long cap;
    ZEND_PARSE_PARAMETERS_START(2,2)
        Z_PARAM_STR(source)
        Z_PARAM_LONG(cap)
    ZEND_PARSE_PARAMETERS_END();
    size_t len=ZSTR_LEN(source);
    if(len>65535||cap<1||cap>16384||kc_lexer_abi()!=0x4b430702u)RETURN_NULL();
    uint32_t bound=(uint32_t)cap;
    if(bound>len+1)bound=(uint32_t)len+1;
    uint16_t *records=safe_emalloc((size_t)bound*7,sizeof(uint16_t),0);
    int32_t n=kc_lex(ZSTR_VAL(source),(uint32_t)len,records,bound);
    if(n<=0||n>(int32_t)bound){efree(records);RETURN_NULL();}
    uint32_t last=0;
    for(int32_t i=0;i<n;i++){
        const uint16_t *a=records+7u*(uint32_t)i;
        if(a[0]>=KC_KIND_COUNT||a[1]<last||a[2]<a[1]||a[2]>len||
            ((i==n-1)!=(a[0]==KC_EOF_ID))||a[3]==0||a[5]==0){
            efree(records);zend_throw_exception(NULL,"Invalid native buffer record",0);RETURN_THROWS();
        }
        last=a[2];
    }
    if(last!=len){efree(records);zend_throw_exception(NULL,"Incomplete native buffer",0);RETURN_THROWS();}
    size_t bytes=(size_t)n*14;
    zend_string *packed=zend_string_alloc(bytes,0);
    unsigned char *p=(unsigned char *)ZSTR_VAL(packed);
    for(size_t i=0;i<(size_t)n*7;i++){
        p[2*i]=(unsigned char)(records[i]&255u);
        p[2*i+1]=(unsigned char)(records[i]>>8);
    }
    p[bytes]=0;
    efree(records);
    RETURN_STR(packed);
}
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_token_at,0,4,IS_OBJECT,1)
    ZEND_ARG_TYPE_INFO(0,source,IS_STRING,0)
    ZEND_ARG_TYPE_INFO(0,packed,IS_STRING,0)
    ZEND_ARG_TYPE_INFO(0,index,IS_LONG,0)
    ZEND_ARG_TYPE_INFO(0,kind,IS_OBJECT,0)
ZEND_END_ARG_INFO()
PHP_FUNCTION(kc_research_token_at) {
    zend_string *source,*packed;zend_long index;zend_object *kind;
    ZEND_PARSE_PARAMETERS_START(4,4)
        Z_PARAM_STR(source)
        Z_PARAM_STR(packed)
        Z_PARAM_LONG(index)
        Z_PARAM_OBJ(kind)
    ZEND_PARSE_PARAMETERS_END();
    size_t len=ZSTR_LEN(source),bytes=ZSTR_LEN(packed);
    if(len>65535||bytes==0||bytes%14!=0||bytes/14>16384||
        index<0||(zend_ulong)index>=bytes/14)RETURN_NULL();
    const unsigned char *p=(const unsigned char *)ZSTR_VAL(packed)+(size_t)index*14;
    uint16_t a[7];
    for(int j=0;j<7;j++)a[j]=read16(p+2*j);
    if(a[0]>=KC_KIND_COUNT||a[2]<a[1]||a[2]>len||a[3]==0||a[5]==0||
        (((size_t)index==bytes/14-1)!=(a[0]==KC_EOF_ID)))RETURN_NULL();
    zend_class_entry *pos=lookup("KaririCode\\Parser\\ValueObject\\Position");
    if(EG(exception))RETURN_THROWS();
    zend_class_entry *span=lookup("KaririCode\\Parser\\ValueObject\\Span");
    if(EG(exception))RETURN_THROWS();
    zend_class_entry *token=lookup("KaririCode\\Parser\\ValueObject\\Token");
    if(EG(exception))RETURN_THROWS();
    zend_class_entry *enum_ce=lookup("KaririCode\\Parser\\Enum\\TokenKind");
    if(EG(exception))RETURN_THROWS();
    if(!pos||!span||!token||!enum_ce||!pos->constructor||!span->constructor||
        !token->constructor||!(enum_ce->ce_flags&ZEND_ACC_ENUM)||kind->ce!=enum_ce)RETURN_NULL();
    zval *name=zend_enum_fetch_case_name(kind);
    if(Z_TYPE_P(name)!=IS_STRING||!zend_string_equals_cstr(Z_STR_P(name),kc_kind_names[a[0]],strlen(kc_kind_names[a[0]])))RETURN_NULL();
    zval points[2],sp,args[3];
    if(position(&points[0],pos,a[3],a[4],a[1])!=SUCCESS)goto failed;
    if(position(&points[1],pos,a[5],a[6],a[2])!=SUCCESS){zval_ptr_dtor(&points[0]);goto failed;}
    zend_result ok=construct(&sp,span,2,points);
    zval_ptr_dtor(&points[0]);zval_ptr_dtor(&points[1]);
    if(ok!=SUCCESS)goto failed;
    ZVAL_OBJ_COPY(&args[0],kind);
    ZVAL_STRINGL(&args[1],ZSTR_VAL(source)+a[1],a[2]-a[1]);
    ZVAL_COPY_VALUE(&args[2],&sp);
    ok=construct(return_value,token,3,args);
    for(int j=0;j<3;j++)zval_ptr_dtor(&args[j]);
    if(ok==SUCCESS)return;
failed:
    if(EG(exception))RETURN_THROWS();
    RETURN_NULL();
}
static const zend_function_entry functions[]={
    PHP_FE(kc_research_buffer,arginfo_buffer)
    PHP_FE(kc_research_token_at,arginfo_token_at)
    PHP_FE_END
};
zend_module_entry kc_buffer_module_entry={
    STANDARD_MODULE_HEADER,"kc_buffer_research",functions,NULL,NULL,NULL,NULL,NULL,
    "0.0.1",STANDARD_MODULE_PROPERTIES
};
ZEND_GET_MODULE(kc_buffer)
