/* Research only: bounded, transactional C lexer for a PHP-only envelope.
 * 7 uint32_t per record: kind, start, end, start line/column, end line/column.
 * All coordinates are bytes; no global state or dynamic allocation.
 * Negative return: decline the entire document, ignore all output.
 */
#include <stdint.h>
#include <stddef.h>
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

static unsigned char lower(unsigned char c) {
    return c>='A' && c<='Z' ? (unsigned char)(c+('a'-'A')) : c;
}
static int eq_lower(const unsigned char *p,uint32_t n,const char *s) {
    size_t m=strlen(s);
    if(n!=m) return 0;
    for(uint32_t i=0;i<n;i++) if(lower(p[i])!=(unsigned char)s[i]) return 0;
    return 1;
}
#include "tables.h"
static int digit(unsigned char c){return c>='0'&&c<='9';}
static int alpha(unsigned char c){c=lower(c);return c>='a'&&c<='z';}
static int name(unsigned char c){return alpha(c)||digit(c)||c=='_'||c>=128;}
static int space(unsigned char c){return c==' '||c=='\t'||c=='\r'||c=='\n';}
static int hex(unsigned char c){c=lower(c);return digit(c)||(c>='a'&&c<='f');}
static void advance(const unsigned char *s,uint32_t a,uint32_t b,uint32_t *line,uint32_t *col){
    for(uint32_t i=a;i<b;i++){if(s[i]=='\n'){++*line;*col=0;}else ++*col;}
}
static int emit(record_word *out,uint32_t cap,uint32_t *count,uint32_t k,uint32_t a,uint32_t b,uint32_t sl,uint32_t sc,uint32_t el,uint32_t ec){
    if(*count>=cap)return 0;
#ifdef KC_COMPACT
    if(k>UINT16_MAX||a>UINT16_MAX||b>UINT16_MAX||sl>UINT16_MAX||sc>UINT16_MAX||el>UINT16_MAX||ec>UINT16_MAX)return 0;
#endif
    record_word *r=out+7u*(*count);
    r[0]=k;r[1]=a;r[2]=b;r[3]=sl;r[4]=sc;r[5]=el;r[6]=ec;
    ++*count;
    return 1;
}
static uint32_t cast_kind(const unsigned char *p,uint32_t n){
    if(eq_lower(p,n,"int")||eq_lower(p,n,"integer"))return K_CastInt;
    if(eq_lower(p,n,"float")||eq_lower(p,n,"double"))return K_CastFloat;
    if(eq_lower(p,n,"string")||eq_lower(p,n,"binary"))return K_CastString;
    if(eq_lower(p,n,"bool")||eq_lower(p,n,"boolean"))return K_CastBool;
    if(eq_lower(p,n,"array"))return K_CastArray;
    if(eq_lower(p,n,"object"))return K_CastObject;
    if(eq_lower(p,n,"unset"))return K_CastUnset;
    if(eq_lower(p,n,"void"))return K_CastVoid;
    return UINT32_MAX;
}
uint32_t kc_lexer_abi(void){return KC_ABI;}
int32_t kc_lex(const char *input,uint32_t n,record_word *out,uint32_t cap){
    const unsigned char *s=(const unsigned char*)input;
    if(!s||!out||n>KC_SOURCE_MAX||cap==0||cap>16384u)return -3;
    if(n<5||!eq_lower(s,5,"<?php"))return -1;
    uint32_t i=5,line=1,col=5,count=0;
    if(!emit(out,cap,&count,K_OpenTag,0,5,1,0,1,5))return -2;
    while(i<n){
        uint32_t a=i,sl=line,sc=col,k=UINT32_MAX,w=0;
        unsigned char ch=s[i], next=i+1<n?s[i+1]:0;
        if(space(ch)){
            do{++i;}while(i<n&&space(s[i]));
            advance(s,a,i,&line,&col);continue;
        }
        if((ch=='#'&&next!='[')||(ch=='/'&&next=='/')){
            i+=ch=='#'?1u:2u;
            while(i<n&&s[i]!='\n'&&!(s[i]=='?'&&i+1<n&&s[i+1]=='>'))++i;
            col+=i-a;continue;
        }
        if(ch=='/'&&next=='*'){
            i+=2;
            while(i+1<n&&!(s[i]=='*'&&s[i+1]=='/'))++i;
            if(i+1>=n)return -1;
            i+=2;advance(s,a,i,&line,&col);continue;
        }
        if(ch=='?'&&next=='>')return -1;
        if(ch=='<'&&n-i>=3&&memcmp(s+i,"<<<",3)==0)return -1;
        if(ch=='#'&&next=='['){k=K_AttributeStart;i+=2;}
        else if(ch=='$'){
            ++i;while(i<n&&name(s[i]))++i;k=K_Variable;
        }else if(digit(ch)||(ch=='.'&&digit(next))){
            k=K_LiteralInteger;
            if(ch=='0'&&(lower(next)=='x'||lower(next)=='o'||lower(next)=='b')){
                unsigned char radix=lower(next);i+=2;
                while(i<n&&(s[i]=='_'||(radix=='x'?hex(s[i]):radix=='o'?(s[i]>='0'&&s[i]<='7'):(s[i]=='0'||s[i]=='1'))))++i;
            }else{
                while(i<n&&(digit(s[i])||s[i]=='_'))++i;
                if(i<n&&s[i]=='.'){k=K_LiteralFloat;++i;while(i<n&&(digit(s[i])||s[i]=='_'))++i;}
                if(i<n&&lower(s[i])=='e'){
                    k=K_LiteralFloat;++i;if(i<n&&(s[i]=='+'||s[i]=='-'))++i;
                    while(i<n&&(digit(s[i])||s[i]=='_'))++i;
                }
            }
        }else if(alpha(ch)||ch=='_'||ch=='\\'||ch>=128){
            ++i;while(i<n&&(name(s[i])||s[i]=='\\'))++i;
            k=keyword(s+a,i-a);
            if(k==K_Identifier&&memchr(s+a,'\\',i-a))k=ch=='\\'?K_FullyQualifiedName:K_QualifiedName;
            if((k==K_KwPrivate||k==K_KwProtected||k==K_KwPublic)&&n-i>=5&&memcmp(s+i,"(set)",5)==0){
                i+=5;k=k==K_KwPrivate?K_KwPrivateSet:k==K_KwProtected?K_KwProtectedSet:K_KwPublicSet;
            }
            // Compound yield/from requires the original scanner's special
            // speculative comment semantics; conservatively decline such files.
            if(k==K_KwYield){
                uint32_t j=i;
                while(j<n&&space(s[j]))++j;
                if(j<n&&(s[j]=='#'||(s[j]=='/'&&j+1<n&&(s[j+1]=='/'||s[j+1]=='*'))))return -1;
                if(j>i&&n-j>=4&&eq_lower(s+j,4,"from"))return -1;
            }
        }else if(ch=='\''||ch=='"'||ch==96){
            int closed=0;
            ++i;
            while(i<n){
                if(s[i]=='\\'){++i;if(i<n)++i;continue;}
                if(s[i++]==ch){closed=1;break;}
            }
            if(!closed)return -1;
            k=ch==96?K_LiteralEncapsedString:K_LiteralString;
        }else{
            if(ch=='('){
                uint32_t j=i+1,b,e;
                while(j<n&&(s[j]==' '||s[j]=='\t'))++j;
                b=j;while(j<n&&alpha(s[j]))++j;e=j;
                while(j<n&&(s[j]==' '||s[j]=='\t'))++j;
                if(j<n&&s[j]==')'&&e>b){
                    k=cast_kind(s+b,e-b);
                    if(k!=UINT32_MAX)i=j+1;
                }
            }
            if(k==UINT32_MAX){
                k=op(s+i,n-i,&w);
                if(k==UINT32_MAX||w==0)return -1;
                i+=w;
            }
        }
        // Lexemes that can contain LF need byte-accurate newline tracking.
        if(k==K_LiteralString||k==K_LiteralEncapsedString)advance(s,a,i,&line,&col);
        else col+=i-a;
        if(!emit(out,cap,&count,k,a,i,sl,sc,line,col))return -2;
    }
    if(!emit(out,cap,&count,K_Eof,n,n,line,col,line,col))return -2;
    return (int32_t)count;
}
