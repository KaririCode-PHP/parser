/* Research ABI v1: one byte per source byte, capped same-class run lengths.
 * Class 1: lexer whitespace; class 2: decimal digits and underscore.
 * Zero for other bytes. Caller allocates exactly n bytes.
 */
#include <stdint.h>
#include <stddef.h>

uint32_t kc_runs_abi(void) { return 1; }

static unsigned kind(unsigned char c) {
    if (c == ' ' || c == '\t' || c == '\r' || c == '\n') return 1;
    if ((c >= '0' && c <= '9') || c == '_') return 2;
    return 0;
}

int kc_runs(const char *source, size_t n, unsigned char *out, size_t cap) {
    if (n > 1048576 || cap < n || (n && (!source || !out))) return -1;
    unsigned prev = 0, length = 0;
    for (size_t i = n; i > 0; --i) {
        unsigned k = kind((unsigned char)source[i-1]);
        length = !k ? 0 : (k == prev ? (length < 255 ? length+1 : 255) : 1);
        out[i-1] = (unsigned char)length;
        prev = k;
    }
    return 0;
}
