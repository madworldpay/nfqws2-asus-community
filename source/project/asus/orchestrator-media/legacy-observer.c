/* The read-only observer protocol for ARM routers with older Linux kernels.
 * Keep the wire format and delivery thresholds in sync with observer.go. */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <ctype.h>
#include <errno.h>
#include <fcntl.h>
#include <inttypes.h>
#include <limits.h>
#include <linux/netlink.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/statfs.h>
#include <sys/time.h>
#include <sys/types.h>
#include <time.h>
#include <unistd.h>

#ifndef NETLINK_NETFILTER
#define NETLINK_NETFILTER 12
#endif

#define HEADER "NFQWS2-MEDIA-1"
#define PREFIX "nfqws2-orchestrator-media."
#define MAX_REQUESTS 64
#define MAX_FILE 16384
#define MAX_ATTRIBUTES 64
#define MAX_BYTES 16777216ULL
#define MAX_PACKETS 1048576ULL
#define NESTED 0x8000
#define ATTR_MASK 0x3fff

struct tuple {
    unsigned char src[16], dst[16], family, protocol;
    uint16_t sport, dport;
};
struct request { unsigned int token; struct tuple flow; };
struct counters {
    uint32_t id;
    uint64_t start, op, ob, rp, rb;
};
struct delivery {
    unsigned int token;
    struct tuple flow;
    struct counters last;
    uint64_t bytes, packets, intervals;
};
struct field { const unsigned char *data; size_t length; };
struct runtime {
    int parent, directory, requests;
    uid_t uid;
    gid_t gid;
    char leaf[64];
};
struct message { unsigned char data[256]; size_t length; };

static uint16_t native16(const unsigned char *p)
{
    uint16_t value;
    memcpy(&value, p, sizeof(value));
    return value;
}
static uint32_t network32(const unsigned char *p)
{
    uint32_t value;
    memcpy(&value, p, sizeof(value));
    return ntohl(value);
}
static uint64_t network64(const unsigned char *p)
{
    return ((uint64_t)network32(p) << 32) | network32(p + 4);
}
static uint16_t network16(const unsigned char *p)
{
    uint16_t value;
    memcpy(&value, p, sizeof(value));
    return ntohs(value);
}
static size_t aligned(size_t value) { return (value + 3) & ~(size_t)3; }

static int attributes(const unsigned char *raw, size_t length,
                      struct field fields[MAX_ATTRIBUTES], unsigned int padding)
{
    memset(fields, 0, MAX_ATTRIBUTES * sizeof(*fields));
    while (length) {
        size_t size;
        unsigned int kind;
        if (length < 4) return 0;
        size = native16(raw);
        kind = native16(raw + 2) & ATTR_MASK;
        if (size < 4 || aligned(size) > length) return 0;
        if (padding && kind == padding) {
            if (size != 4) return 0;
        } else if (kind < MAX_ATTRIBUTES) {
            if (fields[kind].data) return 0;
            fields[kind].data = raw + 4;
            fields[kind].length = size - 4;
        }
        raw += aligned(size);
        length -= aligned(size);
    }
    return 1;
}

static int read_counters(struct field group, uint64_t *packets, uint64_t *bytes)
{
    struct field f[MAX_ATTRIBUTES];
    /* CTA_COUNTERS_PAD may repeat. The old 32-bit attributes are accepted
     * only as a complete pair when the 64-bit attributes are absent. */
    if (!group.data || !attributes(group.data, group.length, f, 5)) return 0;
    if (f[1].length == 8 && f[2].length == 8) {
        *packets = network64(f[1].data); *bytes = network64(f[2].data);
        return 1;
    }
    if (!f[1].data && !f[2].data && f[3].length == 4 && f[4].length == 4) {
        *packets = network32(f[3].data); *bytes = network32(f[4].data);
        return 1;
    }
    return 0;
}

static int matches_tuple(struct field original, const struct tuple *t)
{
    struct field tuple_fields[MAX_ATTRIBUTES], ip[MAX_ATTRIBUTES], proto[MAX_ATTRIBUTES];
    unsigned int s = t->family == AF_INET ? 1 : 3, d = s + 1;
    size_t len = t->family == AF_INET ? 4 : 16;
    if (!original.data || !attributes(original.data, original.length, tuple_fields, 0) ||
        !tuple_fields[1].data || !attributes(tuple_fields[1].data, tuple_fields[1].length, ip, 0) ||
        !tuple_fields[2].data || !attributes(tuple_fields[2].data, tuple_fields[2].length, proto, 0))
        return 0;
    return ip[s].length == len && ip[d].length == len &&
        !memcmp(ip[s].data, t->src, len) && !memcmp(ip[d].data, t->dst, len) &&
        proto[1].length == 1 && proto[1].data[0] == t->protocol &&
        proto[2].length == 2 && network16(proto[2].data) == t->sport &&
        proto[3].length == 2 && network16(proto[3].data) == t->dport;
}

static int response(const unsigned char *raw, size_t length, const struct tuple *t,
                    struct counters *result)
{
    struct field f[MAX_ATTRIBUTES], stamp[MAX_ATTRIBUTES];
    uint32_t status;
    memset(result, 0, sizeof(*result));
    if (length < 4 || raw[0] != t->family || raw[1] ||
        !attributes(raw + 4, length - 4, f, 0) ||
        !matches_tuple(f[1], t) || f[12].length != 4 || f[3].length != 4)
        return 0;
    if (f[18].data && (f[18].length != 2 || network16(f[18].data))) return 0;
    status = network32(f[3].data);
    if (!(status & (1U << 3)) || (status & (1U << 9))) return 0;
    result->id = network32(f[12].data);
    if (f[20].data) {
        if (!attributes(f[20].data, f[20].length, stamp, 3) || stamp[1].length != 8) return 0;
        result->start = network64(stamp[1].data);
    }
    return read_counters(f[9], &result->op, &result->ob) &&
           read_counters(f[10], &result->rp, &result->rb);
}

static void append_attr(struct message *m, uint16_t kind, const void *value, size_t size)
{
    uint16_t length = (uint16_t)(4 + size);
    size_t total = aligned(length);
    /* All callers append fixed-size, bounded tuple fields. */
    memcpy(m->data + m->length, &length, 2);
    memcpy(m->data + m->length + 2, &kind, 2);
    memcpy(m->data + m->length + 4, value, size);
    memset(m->data + m->length + length, 0, total - length);
    m->length += total;
}

static struct message request_message(const struct tuple *t, uint32_t seq)
{
    struct message ip = {{0},0}, proto = {{0},0}, tuple = {{0},0}, message = {{0},0};
    struct nlmsghdr header;
    uint16_t port;
    unsigned int source = t->family == AF_INET ? 1 : 3;
    size_t len = t->family == AF_INET ? 4 : 16;
    append_attr(&ip, source, t->src, len);
    append_attr(&ip, source + 1, t->dst, len);
    append_attr(&proto, 1, &t->protocol, 1);
    port = htons(t->sport); append_attr(&proto, 2, &port, 2);
    port = htons(t->dport); append_attr(&proto, 3, &port, 2);
    append_attr(&tuple, 1 | NESTED, ip.data, ip.length);
    append_attr(&tuple, 2 | NESTED, proto.data, proto.length);
    message.length = NLMSG_HDRLEN + 4;
    message.data[NLMSG_HDRLEN] = t->family;
    append_attr(&message, 1 | NESTED, tuple.data, tuple.length);
    memset(&header, 0, sizeof(header));
    header.nlmsg_len = message.length;
    header.nlmsg_type = 0x101;
    header.nlmsg_flags = NLM_F_REQUEST;
    header.nlmsg_seq = seq;
    memcpy(message.data, &header, sizeof(header));
    return message;
}

static int conntrack_socket(void)
{
    int fd;
    struct sockaddr_nl address;
    struct timeval deadline = {0, 150000};
    memset(&address, 0, sizeof(address));
    address.nl_family = AF_NETLINK;
    fd = socket(AF_NETLINK, SOCK_RAW, NETLINK_NETFILTER);
    if (fd < 0) return -1;
    if (bind(fd, (struct sockaddr *)&address, sizeof(address)) ||
        setsockopt(fd, SOL_SOCKET, SO_RCVTIMEO, &deadline, sizeof(deadline)) ||
        setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &deadline, sizeof(deadline))) {
        close(fd);
        return -1;
    }
    return fd;
}

/* Return 1 for an exact tracked connection, 0 for absent or incomplete
 * counters, -1 for a transport or netlink protocol error. */
static int lookup(int fd, uint32_t seq, const struct tuple *t, struct counters *result)
{
    struct message request = request_message(t, seq);
    struct sockaddr_nl kernel, sender;
    socklen_t address_length = sizeof(sender);
    unsigned char buffer[8192];
    struct nlmsghdr header;
    ssize_t n;
    int32_t error;
    memset(&kernel, 0, sizeof(kernel)); kernel.nl_family = AF_NETLINK;
    memset(&sender, 0, sizeof(sender));
    if (sendto(fd, request.data, request.length, 0, (struct sockaddr *)&kernel, sizeof(kernel)) != (ssize_t)request.length)
        return -1;
    n = recvfrom(fd, buffer, sizeof(buffer), 0, (struct sockaddr *)&sender, &address_length);
    if (n < NLMSG_HDRLEN || sender.nl_family != AF_NETLINK || sender.nl_pid || sender.nl_groups) return -1;
    memcpy(&header, buffer, sizeof(header));
    if (header.nlmsg_seq != seq || header.nlmsg_len < NLMSG_HDRLEN ||
        header.nlmsg_len > (size_t)n || aligned(header.nlmsg_len) != aligned(n))
        return -1;
    if (header.nlmsg_type == NLMSG_ERROR) {
        if (header.nlmsg_len < NLMSG_HDRLEN + sizeof(error)) return -1;
        memcpy(&error, buffer + NLMSG_HDRLEN, sizeof(error));
        return error == -ENOENT ? 0 : -1;
    }
    if (header.nlmsg_type != 0x100) return -1;
    return response(buffer + NLMSG_HDRLEN, header.nlmsg_len - NLMSG_HDRLEN, t, result);
}

static int available(void)
{
    struct tuple flow;
    struct counters ignored;
    int fd, result;
    memset(&flow, 0, sizeof(flow));
    flow.family = AF_INET; flow.protocol = IPPROTO_UDP;
    flow.src[0] = flow.dst[0] = 127; flow.src[3] = flow.dst[3] = 1;
    flow.sport = 1; flow.dport = 443;
    if (geteuid() != 0 || (fd = conntrack_socket()) < 0) return 0;
    result = lookup(fd, 1, &flow, &ignored);
    close(fd);
    return result >= 0;
}

static int number(const char *text, uint64_t limit, uint64_t *result)
{
    uint64_t value = 0;
    if (!*text) return 0;
    while (*text) {
        unsigned int digit;
        if (*text < '0' || *text > '9') return 0;
        digit = *text++ - '0';
        if (value > (limit - digit) / 10) return 0;
        value = value * 10 + digit;
    }
    *result = value;
    return 1;
}
static int hex_digit(char c)
{
    if (c >= '0' && c <= '9') return c - '0';
    if (c >= 'a' && c <= 'f') return c - 'a' + 10;
    return -1;
}
static int address(const char *src, unsigned char *dst, size_t size)
{
    size_t i;
    int a, b, all_zero = 1;
    if (strlen(src) != 2 * size) return 0;
    for (i = 0; i < size; i++) {
        a = hex_digit(src[2*i]); b = hex_digit(src[2*i+1]);
        if (a < 0 || b < 0) return 0;
        dst[i] = a*16+b;
        if (dst[i]) all_zero = 0;
    }
    if (all_zero) return 0;
    if (size == 4) return (dst[0] & 0xf0) != 0xe0;
    return dst[0] != 0xff && memcmp(dst, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12);
}

static size_t parse_requests(char *raw, size_t length, const char *session,
                             struct request rows[MAX_REQUESTS])
{
    char header[128], *line, *next, *parts[7];
    size_t count = 0, i, size;
    uint64_t n;
    int len = snprintf(header, sizeof(header), HEADER "\t%s\n", session);
    if (len <= 0 || length < (size_t)len || raw[length-1] != '\n' ||
        memchr(raw, '\0', length) || memcmp(raw, header, len)) return 0;
    raw[length] = '\0';
    line = raw + len;
    while (*line) {
        struct request row;
        memset(&row, 0, sizeof(row));
        if (count >= MAX_REQUESTS || !(next = strchr(line, '\n'))) return 0;
        *next++ = '\0';
        for (i = 0; i < 7; i++) {
            parts[i] = line;
            line = strchr(line, '\t');
            if (i == 6) { if (line) return 0; }
            else { if (!line) return 0; *line++ = '\0'; }
        }
        if (strcmp(parts[0], "W") || !number(parts[1], 2147483647, &n) || !n) return 0;
        row.token = n;
        if (!strcmp(parts[2], "tcp")) row.flow.protocol = IPPROTO_TCP;
        else if (!strcmp(parts[2], "udp")) row.flow.protocol = IPPROTO_UDP;
        else return 0;
        size = strlen(parts[3]) == 8 ? 4 : strlen(parts[3]) == 32 ? 16 : 0;
        if (!size || !address(parts[3], row.flow.src, size) || !address(parts[5], row.flow.dst, size))
            return 0;
        row.flow.family = size == 4 ? AF_INET : AF_INET6;
        if (!number(parts[4], 65535, &n) || !n) return 0;
        row.flow.sport = n;
        if (!number(parts[6], 65535, &n) || n != 443) return 0;
        row.flow.dport = n;
        for (i = 0; i < count; i++)
            if (rows[i].token == row.token || !memcmp(&rows[i].flow, &row.flow, sizeof(row.flow))) return 0;
        rows[count++] = row;
        line = next;
    }
    return count;
}

static size_t read_requests(const struct runtime *r, struct request rows[MAX_REQUESTS])
{
    int fd = openat(r->requests, "flows.tsv", O_RDONLY | O_NOFOLLOW | O_NONBLOCK);
    struct stat before, after;
    char raw[MAX_FILE+1];
    size_t size = 0, result = 0;
    ssize_t n;
    if (fd < 0) return 0;
    if (fstat(fd, &before) || !S_ISREG(before.st_mode) || before.st_nlink != 1 ||
        before.st_uid != r->uid || before.st_gid != r->gid || before.st_size <= 0 ||
        before.st_size > MAX_FILE) goto done;
    if ((before.st_mode & 0777) != 0600 && (before.st_mode & 0777) != 0640 && (before.st_mode & 0777) != 0644)
        goto done;
    while (size < (size_t)before.st_size) {
        n = read(fd, raw + size, before.st_size - size);
        if (n <= 0) goto done;
        size += n;
    }
    if (read(fd, raw+size, 1) != 0 || fstat(fd, &after) ||
        before.st_dev != after.st_dev || before.st_ino != after.st_ino ||
        before.st_uid != after.st_uid || before.st_gid != after.st_gid || before.st_mode != after.st_mode ||
        before.st_nlink != after.st_nlink || before.st_size != after.st_size ||
        before.st_mtime != after.st_mtime || before.st_ctime != after.st_ctime) goto done;
    result = parse_requests(raw, size, r->leaf, rows);
done:
    close(fd);
    return result;
}

static uint64_t capadd(uint64_t a, uint64_t b, uint64_t cap)
{
    return a >= cap || b >= cap-a ? cap : a+b;
}
static struct delivery advance(const struct delivery *previous, const struct request *request,
                               const struct counters *sample)
{
    struct delivery next;
    uint64_t bytes, packets;
    memset(&next, 0, sizeof(next));
    next.token = request->token; next.flow = request->flow; next.last = *sample;
    if (!previous || memcmp(&previous->flow, &request->flow, sizeof(request->flow)) ||
        previous->last.id != sample->id || previous->last.start != sample->start ||
        sample->op < previous->last.op || sample->ob < previous->last.ob ||
        sample->rp < previous->last.rp || sample->rb < previous->last.rb) return next;
    next.bytes=previous->bytes; next.packets=previous->packets; next.intervals=previous->intervals;
    bytes=sample->rb-previous->last.rb; packets=sample->rp-previous->last.rp;
    if (bytes >= 16384 && packets >= 8 && sample->op-previous->last.op >= 2 &&
        sample->ob-previous->last.ob >= 64) {
        next.bytes=capadd(next.bytes,bytes,MAX_BYTES);
        next.packets=capadd(next.packets,packets,MAX_PACKETS);
        next.intervals=capadd(next.intervals,1,64);
    }
    return next;
}
static uint64_t monotonic_ms(void)
{
    struct timespec value;
    if (clock_gettime(CLOCK_MONOTONIC, &value)) return 0;
    return (uint64_t)value.tv_sec * 1000 + value.tv_nsec/1000000;
}
static size_t sample_requests(const struct request *request, size_t count,
                              const struct delivery *previous, size_t previous_count,
                              struct delivery *next)
{
    uint64_t deadline = monotonic_ms()+750;
    size_t i,j, n=0;
    int fd, found;
    if (!count || (fd=conntrack_socket()) < 0) return 0;
    for (i=0; i<count && monotonic_ms()<deadline; i++) {
        struct counters sample;
        const struct delivery *old=NULL;
        found=lookup(fd,(uint32_t)i+1,&request[i].flow,&sample);
        if (found < 0) { n=0; break; }
        if (!found) continue;
        for(j=0;j<previous_count;j++) if(previous[j].token==request[i].token) {old=&previous[j];break;}
        next[n++]=advance(old,&request[i],&sample);
    }
    close(fd);
    return n;
}

static int snapshot(const struct runtime *r, const struct delivery *rows, size_t count)
{
    char temporary[64];
    int fd, ok=1;
    FILE *file;
    size_t i;
    snprintf(temporary,sizeof(temporary),".snapshot-%ld",(long)getpid());
    fd=openat(r->directory,temporary,O_WRONLY|O_CREAT|O_EXCL|O_NOFOLLOW,0600);
    if(fd<0) return 0;
    file=fdopen(fd,"w");
    if(!file){close(fd);unlinkat(r->directory,temporary,0);return 0;}
    if(fprintf(file,HEADER "\t%s\t%ld\n",r->leaf,(long)time(NULL))<0)ok=0;
    for(i=0;ok&&i<count;i++)
        if(fprintf(file,"R\t%u\t%" PRIu64 "\t%" PRIu64 "\t%" PRIu64 "\n",
                   rows[i].token,rows[i].bytes,rows[i].packets,rows[i].intervals)<0)ok=0;
    if(fflush(file)||fchown(fd,0,r->gid)||fchmod(fd,0640))ok=0;
    if(fclose(file))ok=0;
    if(ok&&renameat(r->directory,temporary,r->directory,"snapshot.tsv")==0)return 1;
    unlinkat(r->directory,temporary,0);
    return 0;
}

static int root_directory(const char *path, int sticky)
{
    struct stat s;
    return !lstat(path,&s)&&S_ISDIR(s.st_mode)&&s.st_uid==0&&
        (!(s.st_mode&0022)||(sticky&&(s.st_mode&S_ISVTX)));
}
static int secure_parent(const char *path)
{
    char resolved[PATH_MAX];
    struct statfs fs;
    if(!realpath(path,resolved)||!root_directory(resolved,0))return 0;
    if(!strcmp(resolved,"/run")||!strcmp(resolved,"/var/run"))return 1;
    if(!strcmp(resolved,"/tmp/run"))return root_directory("/tmp",1);
    if(!strcmp(resolved,"/dev/shm"))return root_directory("/dev",0)&&
        !statfs(resolved,&fs)&&((unsigned long)fs.f_type==0x01021994UL||(unsigned long)fs.f_type==0x858458f6UL);
    return 0;
}
static int open_runtime(const char *path, struct runtime *r)
{
    char parent[PATH_MAX], *slash;
    const char *leaf;
    struct stat s;
    size_t i, n=strlen(path);
    if(n>=sizeof(parent))return 0;
    memcpy(parent,path,n+1);
    slash=strrchr(parent,'/');
    if(!slash)return 0;
    leaf=slash+1;*slash='\0';
    if(strlen(leaf)!=strlen(PREFIX)+6||strncmp(leaf,PREFIX,strlen(PREFIX)))return 0;
    for(i=strlen(PREFIX);leaf[i];i++)if(!isalnum((unsigned char)leaf[i]))return 0;
    if(!secure_parent(parent))return 0;
    strcpy(r->leaf,leaf);
    r->parent=open(parent,O_RDONLY|O_DIRECTORY);
    if(r->parent<0)return 0;
    r->directory=openat(r->parent,r->leaf,O_RDONLY|O_DIRECTORY|O_NOFOLLOW);
    if(r->directory<0||fstat(r->directory,&s)||s.st_uid!=0||s.st_gid==0||(s.st_mode&07777)!=0710)return 0;
    r->gid=s.st_gid;
    r->requests=openat(r->directory,"requests",O_RDONLY|O_DIRECTORY|O_NOFOLLOW);
    if(r->requests<0||fstat(r->requests,&s)||s.st_uid==0||s.st_gid!=r->gid||(s.st_mode&07777)!=0700)return 0;
    r->uid=s.st_uid;
    return 1;
}
static void close_runtime(struct runtime *r)
{
    if(r->requests>=0)close(r->requests);
    if(r->directory>=0)close(r->directory);
    if(r->parent>=0)close(r->parent);
}
static void cleanup(const struct runtime *r)
{
    fchmod(r->requests,0);
    unlinkat(r->requests,"flows.tsv",0);
    unlinkat(r->requests,"flows.tmp",0);
    unlinkat(r->directory,"requests",AT_REMOVEDIR);
    unlinkat(r->directory,"snapshot.tsv",0);
    unlinkat(r->directory,"worker.pid",0);
    unlinkat(r->directory,"stop",0);
    unlinkat(r->parent,r->leaf,AT_REMOVEDIR);
}

static int process_start(pid_t pid, uint64_t *start)
{
    char path[64], line[4096], *field, *end;
    FILE *file;
    int index;
    snprintf(path,sizeof(path),"/proc/%ld/stat",(long)pid);
    file=fopen(path,"r");
    if(!file)return 0;
    if(!fgets(line,sizeof(line),file)){fclose(file);return 0;}
    fclose(file);
    field=strrchr(line,')');
    if(!field||field[1]!=' '||field[2]=='Z')return 0;
    field+=2;
    for(index=0;index<19;index++){
        field=strchr(field,' ');
        if(!field)return 0;
        while(*field==' ')field++;
    }
    end=strchr(field,' ');
    if(!end)return 0;
    *end='\0';
    return number(field,UINT64_MAX,start);
}
static int process_identity(pid_t pid, const struct runtime *r)
{
    FILE *file;
    char path[64], line[256];
    unsigned int uid=0,gid=0,real,effective;
    snprintf(path,sizeof(path),"/proc/%ld/status",(long)pid);
    file=fopen(path,"r");if(!file)return 0;
    while(fgets(line,sizeof(line),file)){
        if(sscanf(line,"Uid: %u %u",&real,&effective)==2)uid=effective;
        if(sscanf(line,"Gid: %u %u",&real,&effective)==2)gid=effective;
    }
    fclose(file);
    return uid==r->uid&&gid==r->gid;
}
static int observe(const char *path,pid_t pid,uint64_t start)
{
    struct runtime r={-1,-1,-1,0,0,{0}};
    struct request requests[MAX_REQUESTS];
    struct delivery previous[MAX_REQUESTS],next[MAX_REQUESTS];
    struct stat stop;
    size_t count=0,n;
    uint64_t actual;
    int outcome=1;
    if(!open_runtime(path,&r))goto done;
    if(!process_identity(pid,&r)){cleanup(&r);goto done;}
    for(;;){
        if(!process_start(pid,&actual)||actual!=start||!fstatat(r.directory,"stop",&stop,AT_SYMLINK_NOFOLLOW)){
            cleanup(&r);outcome=0;break;
        }
        n=read_requests(&r,requests);
        n=sample_requests(requests,n,previous,count,next);
        if(!snapshot(&r,next,n)){
            unlinkat(r.directory,"snapshot.tsv",0);
            unlinkat(r.directory,"worker.pid",0);
            break;
        }
        memcpy(previous,next,n*sizeof(*next));count=n;
        sleep(5);
    }
done:
    close_runtime(&r);
    return outcome;
}

int main(int argc,char **argv)
{
    uint64_t pid,start;
    if(argc==2&&!strcmp(argv[1],"--available"))return available()?0:1;
    if(argc!=4||geteuid()!=0||!number(argv[2],INT_MAX,&pid)||pid<=1||
       !number(argv[3],UINT64_MAX,&start))return 2;
    return observe(argv[1],(pid_t)pid,start);
}
