#include <stdint.h>
#include <stdlib.h>
#include <assert.h>
#include <string.h>
#ifdef KC_COMPACT
typedef uint16_t record_word;
#define KC_SOURCE_MAX 65535u
#define KC_ABI 0x4b430702u
#else
typedef uint32_t record_word;
#define KC_SOURCE_MAX 65536u
#define KC_ABI 0x4b430701u
#endif
int32_t kc_lex(const char *,uint32_t,record_word *,uint32_t);
static uint32_t rnd=0x7a56c2f1u;
static uint32_t next(void){rnd^=rnd<<13;rnd^=rnd>>17;rnd^=rnd<<5;return rnd;}
int main(void){
    unsigned char s[65536];
    record_word *out=malloc((7u*16384u+2u)*sizeof(record_word));
    assert(out);
    for(uint32_t trial=0;trial<30000;trial++){
        uint32_t n=trial%1000==0?65536u:5u+next()%512u;
        uint32_t cap=trial%2?16384u:1u+next()%128u;
        memcpy(s,"<?php",5);
        for(uint32_t i=5;i<n;i++)s[i]=(unsigned char)next();
        out[0]=0x5678u;out[7u*cap+1u]=0x4321u;
        int32_t rc=kc_lex((const char*)s,n,out+1,cap);
        assert(rc>=-3&&rc<=(int32_t)cap);
        assert(out[0]==0x5678u&&out[7u*cap+1u]==0x4321u);
        if(rc>0){
            uint32_t prev=0;
            for(int32_t i=0;i<rc;i++){record_word *r=out+1+7u*(uint32_t)i;assert(r[1]>=prev&&r[2]>=r[1]&&r[2]<=n);prev=r[2];}
            assert(prev==n);
        }
    }
    memset(s,';',sizeof(s));memcpy(s,"<?php",5);
    assert(kc_lex((const char*)s,KC_SOURCE_MAX,out+1,16384)==-2);
#ifdef KC_COMPACT
    assert(kc_lex((const char*)s,sizeof(s),out+1,16384)==-3);
#endif
    memset(s,' ',sizeof(s));memcpy(s,"<?php",5);
    assert(kc_lex((const char*)s,KC_SOURCE_MAX,out+1,16384)==2);
    assert(out[1+7+2]==KC_SOURCE_MAX&&out[1+7+6]==KC_SOURCE_MAX);
    memset(s,'\n',sizeof(s));memcpy(s,"<?php",5);
    assert(kc_lex((const char*)s,KC_SOURCE_MAX,out+1,16384)==2);
    assert(out[1+7+5]==KC_SOURCE_MAX-4&&out[1+7+6]==0);
    free(out);return 0;
}
