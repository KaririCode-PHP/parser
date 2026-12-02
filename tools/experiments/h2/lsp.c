/* Versioned, bounded research ABI. Little-endian u32 pairs in and triples out.
 * Counts bytes exactly as the current LSP bridge, not a UTF-8 validator.
 * Queries must be ordered by start, then end; no retained state or heap.
 */
#include <stdint.h>
#include <stddef.h>
uint32_t kc_lsp_abi(void) { return 1; }
static uint32_t read32(const unsigned char *p) {
    return (uint32_t)p[0] | (uint32_t)p[1]<<8 | (uint32_t)p[2]<<16 | (uint32_t)p[3]<<24;
}
static void write32(unsigned char *p, uint32_t v) {
    for (unsigned i=0; i<4; ++i) p[i]=(unsigned char)(v>>(8*i));
}
int kc_lsp(const char *src, size_t n, const char *raw, size_t count, unsigned char *out, size_t cap) {
    if (n>1048576 || count>2048 || cap<count*12 || !src || !raw || !out) return -1;
    const unsigned char *q=(const unsigned char *)raw;
    uint32_t start=0, pos=0, cont=0, lead=0;
    for (size_t i=0; i<count; ++i) {
        uint32_t a=read32(q+8*i), b=read32(q+8*i+4);
        if (a>b || b>n || (i && (a<start || (a==start && b<pos)))) return -2;
        if (!i || a!=start) {start=pos=a; cont=lead=0;}
        while (pos<b) {
            unsigned char x=(unsigned char)src[pos++];
            cont+=(x>=0x80 && x<=0xbf);
            lead+=(x>=0xf0 && x<=0xf4);
        }
        write32(out+12*i,b-a);
        write32(out+12*i+4,b-a-cont+lead);
        write32(out+12*i+8,b-a-cont);
    }
    return 0;
}
