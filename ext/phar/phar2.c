/*
  +----------------------------------------------------------------------+
  | Copyright © The PHP Group and Contributors.                          |
  +----------------------------------------------------------------------+
  | This source file is subject to the Modified BSD License that is      |
  | bundled with this package in the file LICENSE, and is available      |
  | through the World Wide Web at <https://www.php.net/license/>.        |
  |                                                                      |
  | SPDX-License-Identifier: BSD-3-Clause                                |
  +----------------------------------------------------------------------+
*/

/* PHAR version 2.0.0: files are compressed together in blocks, and the index is compressed.
 *
 *   stub, up to and including "__HALT_COMPILER(); ?>\r\n"
 *   uint32  length of the header, without this field
 *   uint32  0; version 1 has the number of files here and refuses to read an archive without files
 *   uint16  0x2000, big-endian as in version 1
 *   uint32  flags, 0; archives with unknown flags are refused
 *   uint32  size of the unpacked index
 *           index, one zstd frame
 *   uint32  type of the signature
 *   uint32  length of the signature
 *           signature of everything before its type
 *           blocks, zstd frames
 *
 * The index has the SHA-256 of each block, so the signature covers the blocks too, but a block is
 * only read and checked when a file in it is needed:
 *
 *   string  alias, or ""
 *   string  serialized metadata, or ""
 *   uint32  number of blocks
 *           for each block: uint32 compressed size, uint32 size, 32 bytes SHA-256 of the compressed block
 *   uint32  number of files
 *   uint32  size of the names
 *   uint32  size of the metadata of the files
 *           5 columns with one uint32 for each file:
 *             block that has the contents, 0 for an empty file or a directory
 *             size
 *             modification time
 *             permissions
 *             1 + position in the metadata of the files, or 0
 *           names, sorted by bytes, each with a zero byte behind it; the name of a directory ends with "/"
 *           metadata of the files, as strings
 *
 * A string is its uint32 length and its bytes. Numbers are little-endian. The files of a block are
 * stored one after the other, in the order of the index. */

#include "phar_internal.h"
#include "ext/hash/php_hash.h"
#include "ext/hash/php_hash_sha.h"
#include "ext/standard/crc32.h"
#include "zend_exceptions.h"
#include "zend_smart_str.h"
#include "zend_language_scanner.h"
#include "zend_language_scanner_defs.h"
#include <zend_language_parser.h>
#ifdef HAVE_PHAR_ZSTD
# include <zstd.h>
#endif
#ifndef PHP_WIN32
# include <fcntl.h>
# include <unistd.h>
#endif

#define PHAR_BLOCK_SIZE (256 * 1024) /* for writing; any size can be read */
#define PHAR_MAX_INDEX (100 * 1024 * 1024)
#define PHAR_MAX_KEPT 16 /* archives per process; more are read in each request */

void phar_blocks_free(phar_blocks *blocks, bool persistent) /* {{{ */
{
	/* an archive that is kept between requests is only freed when the current one has not used it */
	for (int i = 0; !persistent && i < PHAR_BLOCK_CACHE; i++) {
		if (PHAR_G(block_cache)[i].blocks == blocks) {
			zend_string_release(PHAR_G(block_cache)[i].data);
			memset(&PHAR_G(block_cache)[i], 0, sizeof(PHAR_G(block_cache)[i]));
		}
	}
#ifndef PHP_WIN32
	if (blocks->fd >= 0) {
		close(blocks->fd);
	}
#endif
	pefree(blocks, persistent);
}
/* }}} */

void phar_block_cache_clear(void) /* {{{ */
{
	for (int i = 0; i < PHAR_BLOCK_CACHE; i++) {
		if (PHAR_G(block_cache)[i].data) {
			zend_string_release(PHAR_G(block_cache)[i].data);
		}
	}
	memset(PHAR_G(block_cache), 0, sizeof(PHAR_G(block_cache)));
}
/* }}} */

/* {{{ index */

enum { PHAR_INDEX_BLOCK, PHAR_INDEX_SIZE, PHAR_INDEX_MTIME, PHAR_INDEX_PERMS, PHAR_INDEX_METADATA, PHAR_INDEX_COLUMNS };

static uint32_t phar_uint32(const char *p)
{
	const unsigned char *u = (const unsigned char *) p;
	return u[0] | u[1] << 8 | u[2] << 16 | (uint32_t) u[3] << 24;
}

static uint32_t phar_index_value(const phar_index *index, uint32_t i, int column)
{
	return phar_uint32(index->columns + ((size_t) column * index->files + i) * 4);
}

/* Compares a name with path, or with path + "/". In the second case 0 means that the name starts with it. */
static int phar_index_cmp(const phar_index *index, uint32_t i, const char *path, size_t len, bool slash)
{
	const char *name = index->names + index->name[i];
	size_t name_len = index->name[i + 1] - index->name[i] - 1;
	int c = memcmp(name, path, MIN(name_len, len));

	if (c || name_len < len) {
		return c ? c : -1;
	}
	if (name_len == len) {
		return slash ? -1 : 0;
	}
	return slash ? (unsigned char) name[len] - '/' : 1;
}

/* The first file that phar_index_cmp() finds equal, or UINT32_MAX. */
static uint32_t phar_index_find(const phar_index *index, const char *path, size_t len, bool slash)
{
	uint32_t low = 0, high = index->files;

	while (low < high) {
		uint32_t mid = low + (high - low) / 2;
		if (phar_index_cmp(index, mid, path, len, slash) < 0) {
			low = mid + 1;
		} else {
			high = mid;
		}
	}
	return low < index->files && phar_index_cmp(index, low, path, len, slash) == 0 ? low : UINT32_MAX;
}

static phar_entry_info *phar_index_entry(phar_archive_data *phar, uint32_t i)
{
	const phar_index *index = phar->index;
	const char *name = index->names + index->name[i];
	size_t name_len = index->name[i + 1] - index->name[i] - 1;
	uint32_t metadata = phar_index_value(index, i, PHAR_INDEX_METADATA);
	phar_entry_info entry = {
		.phar = phar,
		.uncompressed_filesize = phar_index_value(index, i, PHAR_INDEX_SIZE),
		.timestamp = phar_index_value(index, i, PHAR_INDEX_MTIME),
		.flags = phar_index_value(index, i, PHAR_INDEX_PERMS) & PHAR_ENT_PERM_MASK,
		.header_offset = phar_index_value(index, i, PHAR_INDEX_BLOCK),
		.offset_abs = index->offset[i],
		.is_persistent = phar->is_persistent,
		.is_crc_checked = true, /* the hash of the block is */
		.manifest_pos = i,
	};

	entry.is_dir = name[name_len - 1] == '/';
	name_len -= entry.is_dir;
	if (entry.is_dir) {
		entry.flags |= PHAR_ENT_PERM_DEF_DIR;
	} else {
		entry.flags |= PHAR_ENT_COMPRESSED_ZSTD;
		entry.in_block = true;
	}
	entry.compressed_filesize = entry.uncompressed_filesize;
	entry.old_flags = entry.flags;
	entry.filename = zend_string_init(name, name_len, phar->is_persistent);
	if (phar->is_persistent) {
		GC_MAKE_PERSISTENT_LOCAL(entry.filename);
	}
	if (metadata) {
		const char *s = index->metadata + metadata - 1;
		phar_parse_metadata_lazy(s + 4, &entry.metadata_tracker, phar_uint32(s), phar->is_persistent);
	}
	phar_set_inode(&entry);
	return zend_hash_add_mem(&phar->manifest, entry.filename, &entry, sizeof(entry));
}

phar_entry_info *phar_find_entry(phar_archive_data *phar, const char *path, size_t len)
{
	phar_entry_info *entry = zend_hash_str_find_ptr(&phar->manifest, path, len);
	uint32_t i;

	if (entry || !phar->index || !len) {
		return entry;
	}
	i = phar_index_find(phar->index, path, len, false);
	if (i == UINT32_MAX) {
		i = phar_index_find(phar->index, path, len, true);
		if (i == UINT32_MAX || phar->index->name[i + 1] - phar->index->name[i] - 1 != len + 1) {
			return NULL;
		}
	} else if (path[len - 1] == '/') {
		return NULL; /* the entry of a directory has no slash */
	}
	return phar_index_entry(phar, i);
}

/* Whether the archive has files in this directory. */
bool phar_has_dir(const phar_archive_data *phar, const char *path, size_t len)
{
	return zend_hash_str_exists(&phar->virtual_dirs, path, len)
		|| (phar->index && len && phar_index_find(phar->index, path, len, true) != UINT32_MAX);
}

/* Adds the names in a directory to names. The root has the length 0. */
void phar_index_list(const phar_index *index, const char *dir, size_t len, HashTable *names)
{
	size_t skip = len ? len + 1 : 0;
	uint32_t i = len ? phar_index_find(index, dir, len, true) : 0;

	while (i < index->files && (!len || phar_index_cmp(index, i, dir, len, true) == 0)) {
		const char *path = index->names + index->name[i], *name = path + skip;
		size_t name_len = index->name[i + 1] - index->name[i] - 1 - skip;
		const char *slash = memchr(name, '/', name_len);

		if (slash) {
			name_len = slash - name;
		}
		if (name_len && (len || !phar_path_is_magic_phar_ex(path, index->name[i + 1] - index->name[i] - 1))) {
			zval dummy;
			ZVAL_NULL(&dummy);
			zend_hash_str_update(names, name, name_len, &dummy);
		}
		i++;
		if (slash) {
			/* continue behind the last file of this directory */
			uint32_t high = index->files;
			while (i < high) {
				uint32_t mid = i + (high - i) / 2;
				if (phar_index_cmp(index, mid, path, slash - path, true) <= 0) {
					i = mid + 1;
				} else {
					high = mid;
				}
			}
		}
	}
}

/* Creates the entries of all files. */
void phar_load_index(phar_archive_data *phar)
{
	phar_index *index = phar->index;

	if (!index) {
		return;
	}
	zend_hash_extend(&phar->manifest, index->files, false);
	for (uint32_t i = 0; i < index->files; i++) {
		const char *name = index->names + index->name[i];
		size_t len = index->name[i + 1] - index->name[i] - 1;
		len -= name[len - 1] == '/';
		if (!zend_hash_str_exists(&phar->manifest, name, len)) {
			phar_index_entry(phar, i);
		}
		phar_add_virtual_dirs(phar, name, len);
	}
	phar->index = NULL;
	pefree(index, phar->is_persistent);
}
/* }}} */

/* Removes comments and indentation. Lines keep their numbers, so error messages and stack traces still fit the source. */
zend_string *phar_strip_comments(zend_string *source, bool keep_doc_comments)
{
	const char *code = ZSTR_VAL(source), *end = code + ZSTR_LEN(source);
	smart_str out = {0};
	zend_lex_state original;
	zval zv, token;
	int type;

	/* only the command line skips this line, include prints it */
	if (end - code > 2 && code[0] == '#' && code[1] == '!') {
		code = memchr(code, '\n', end - code);
		if (!code) {
			return zend_string_copy(source);
		}
		code++;
	}
	if (end - code < 6 || memcmp(code, "<?php", 5) != 0 || !isspace((unsigned char) code[5])) {
		return zend_string_copy(source);
	}

	ZVAL_STRINGL(&zv, code, end - code);
	zend_save_lexical_state(&original);
	zend_prepare_string_for_scanning(&zv, ZSTR_EMPTY_ALLOC());
	LANG_SCNG(yy_state) = yycINITIAL;
	if (code != ZSTR_VAL(source)) {
		/* the line of #! moves behind the opening tag */
		smart_str_appends(&out, "<?php\n");
	}

	bool first = true, whole = false;
	ZVAL_UNDEF(&token);
	while ((type = lex_scan(&token, NULL))) {
		const char *text = (const char *) LANG_SCNG(yy_text);
		size_t len = LANG_SCNG(yy_leng);
		if (type == T_HALT_COMPILER) {
			whole = true; /* the data behind it is found by its offset */
		} else if (first && code != ZSTR_VAL(source)) {
			smart_str_appendl(&out, text + 5, len - 5);
		} else if (type == T_WHITESPACE || type == T_COMMENT || (type == T_DOC_COMMENT && !keep_doc_comments)) {
			bool newline = false;
			for (size_t i = 0; i < len; i++) {
				if (text[i] == '\n' || (text[i] == '\r' && (i + 1 == len || text[i + 1] != '\n'))) {
					smart_str_appendc(&out, '\n');
					newline = true;
				}
			}
			if (!newline) {
				smart_str_appendc(&out, ' ');
			}
		} else {
			smart_str_appendl(&out, text, len);
		}
		first = false;
		CG(increment_lineno) = 0;
		if (Z_TYPE(token) != IS_UNDEF) {
			zval_ptr_dtor_nogc(&token);
			ZVAL_UNDEF(&token);
		}
		if (whole) {
			break;
		}
	}
	zval_ptr_dtor_str(&zv);
	zend_restore_lexical_state(&original);
	/* A file that cannot be scanned stays as it is, like in token_get_all(). */
	if (EG(exception)) {
		zend_clear_exception();
		whole = true;
	}
	if (whole) {
		smart_str_free(&out);
		return zend_string_copy(source);
	}
	return smart_str_extract(&out);
}

zend_string *phar_read_entry(phar_entry_info *entry, char **error)
{
	if (phar_open_entry_fp(entry, error, false) != SUCCESS) {
		return NULL;
	}
	zend_string *data = NULL;
	if (phar_get_efp(entry, false) && phar_seek_efp(entry, 0, SEEK_SET, 0, false) == 0) {
		data = entry->uncompressed_filesize ? php_stream_copy_to_mem(phar_get_efp(entry, false), entry->uncompressed_filesize, false) : ZSTR_EMPTY_ALLOC();
	}
	if (!data || ZSTR_LEN(data) != entry->uncompressed_filesize) {
		if (data) {
			zend_string_release(data);
		}
		spprintf(error, 0, "unable to read file \"%s\" while creating new phar \"%s\"", ZSTR_VAL(entry->filename), ZSTR_VAL(entry->phar->fname));
		return NULL;
	}
	return data;
}

#ifdef HAVE_PHAR_ZSTD
/* {{{ reading */
typedef struct {
	const char *p;
	const char *end;
	bool ok;
} phar_reader;

static uint32_t phar_get_uint32(phar_reader *r)
{
	if (r->end - r->p < 4) {
		r->ok = false;
		return 0;
	}
	const unsigned char *p = (const unsigned char *) r->p;
	r->p += 4;
	return p[0] | (p[1] << 8) | (p[2] << 16) | ((uint32_t) p[3] << 24);
}

static const char *phar_get_bytes(phar_reader *r, size_t len)
{
	if ((size_t) (r->end - r->p) < len) {
		r->ok = false;
		return NULL;
	}
	r->p += len;
	return r->p - len;
}

static const char *phar_get_string(phar_reader *r, uint32_t *len)
{
	*len = phar_get_uint32(r);
	return phar_get_bytes(r, *len);
}

static bool phar_read_at(phar_archive_data *phar, char *buf, size_t len, zend_off_t offset)
{
#ifndef PHP_WIN32
	if (phar->blocks->fd >= 0) {
		while (len) {
			ssize_t n = pread(phar->blocks->fd, buf, len, offset);
			if (n < 0 && errno == EINTR) {
				continue;
			}
			if (n <= 0) {
				return false;
			}
			buf += n;
			len -= n;
			offset += n;
		}
		return true;
	}
#endif
	php_stream *fp = phar_open_archive_fp(phar);
	return fp && php_stream_seek(fp, offset, SEEK_SET) == 0 && php_stream_read(fp, buf, len) == (ssize_t) len;
}

static bool phar_unpack(char *dst, size_t size, const char *src, size_t packed)
{
	ZSTD_DCtx *dctx = ZSTD_createDCtx();
	size_t n = dctx ? ZSTD_decompressDCtx(dctx, dst, size, src, packed) : 0;
	ZSTD_freeDCtx(dctx);
	return dctx && n == size;
}

static void phar_sha256(unsigned char digest[32], const char *data, size_t len)
{
	PHP_SHA256_CTX context;
	PHP_SHA256Init(&context);
	PHP_SHA256Update(&context, (const unsigned char *) data, len);
	PHP_SHA256Final(digest, &context);
}

/* Returns the unpacked block that contains the file. */
zend_string *phar_get_block(const phar_entry_info *entry, char **error)
{
	phar_archive_data *phar = entry->phar;
	const uint32_t n = entry->header_offset;
	int slot = 0;

	if (!entry->uncompressed_filesize) {
		return ZSTR_EMPTY_ALLOC();
	}
	for (int i = 0; i < PHAR_BLOCK_CACHE; i++) {
		if (PHAR_G(block_cache)[i].blocks == phar->blocks && PHAR_G(block_cache)[i].block == n) {
			PHAR_G(block_cache)[i].used = ++PHAR_G(block_tick);
			return zend_string_copy(PHAR_G(block_cache)[i].data);
		}
		if (PHAR_G(block_cache)[i].used < PHAR_G(block_cache)[slot].used) {
			slot = i;
		}
	}

	const phar_block *b = &phar->blocks->block[n];
	unsigned char digest[32];
	char *packed = emalloc(b->packed);
	zend_string *data = NULL;

	if (!phar_read_at(phar, packed, b->packed, b->offset)) {
		spprintf(error, 0, "phar error: cannot read file \"%s\" in phar \"%s\"", ZSTR_VAL(entry->filename), ZSTR_VAL(phar->fname));
	} else if (phar_sha256(digest, packed, b->packed), memcmp(digest, b->sha256, sizeof(digest)) != 0) {
		spprintf(error, 0, "phar error: internal corruption of phar \"%s\" (hash mismatch on file \"%s\")", ZSTR_VAL(phar->fname), ZSTR_VAL(entry->filename));
	} else {
		data = zend_string_alloc(b->size, false);
		if (!phar_unpack(ZSTR_VAL(data), b->size, packed, b->packed)) {
			zend_string_efree(data);
			data = NULL;
			spprintf(error, 0, "phar error: internal corruption of phar \"%s\" (cannot decompress file \"%s\")", ZSTR_VAL(phar->fname), ZSTR_VAL(entry->filename));
		}
	}
	efree(packed);
	if (!data) {
		return NULL;
	}
	ZSTR_VAL(data)[b->size] = '\0';
	if (PHAR_G(block_cache)[slot].data) {
		zend_string_release(PHAR_G(block_cache)[slot].data);
	}
	PHAR_G(block_cache)[slot].blocks = phar->blocks;
	PHAR_G(block_cache)[slot].block = n;
	PHAR_G(block_cache)[slot].used = ++PHAR_G(block_tick);
	PHAR_G(block_cache)[slot].data = data;
	return zend_string_copy(data);
}

/* Fills phar->blocks and phar->manifest. Everything that is read later is checked here. */
static bool phar_read_index(phar_archive_data *phar, phar_reader *r, zend_off_t blocks_start, zend_off_t file_size)
{
	const bool persistent = phar->is_persistent;
	uint32_t len, count;
	const char *s;

	s = phar_get_string(r, &len);
	if (!r->ok || !phar_validate_alias(s, len)) {
		return false;
	}
	if (len) {
		phar->alias = pestrndup(s, len, persistent);
		phar->alias_len = len;
	}
	s = phar_get_string(r, &len);
	if (!r->ok) {
		return false;
	}
	phar_parse_metadata_lazy(s, &phar->metadata_tracker, len, persistent);

	count = phar_get_uint32(r);
	if (!r->ok || count > (size_t) (r->end - r->p) / 40) {
		return false;
	}
	phar->blocks = safe_pemalloc(count, sizeof(phar_block), sizeof(phar_blocks), persistent);
	phar->blocks->fd = -1;
	phar->blocks->count = count;
	for (uint32_t i = 0; i < count; i++) {
		phar_block *b = &phar->blocks->block[i];
		b->offset = blocks_start;
		b->packed = phar_get_uint32(r);
		b->size = phar_get_uint32(r);
		memcpy(b->sha256, phar_get_bytes(r, sizeof(b->sha256)), sizeof(b->sha256));
		if (b->packed > file_size - blocks_start || !b->packed || !b->size || b->size > INT32_MAX) {
			return false;
		}
		blocks_start += b->packed;
	}

	/* the block from here on is copied as it is, with two more columns */
	count = phar_get_uint32(r);
	uint32_t names_size = phar_get_uint32(r), metadata_size = phar_get_uint32(r);
	size_t left = r->end - r->p;
	if (!r->ok || count > left / (PHAR_INDEX_COLUMNS * 4) || (uint64_t) count * PHAR_INDEX_COLUMNS * 4 + names_size + metadata_size != left) {
		return false;
	}
	phar_index *index = pemalloc(sizeof(*index) + ((size_t) count * 2 + 1) * sizeof(uint32_t) + left, persistent);
	phar->index = index;
	index->files = count;
	index->name = (uint32_t *) (index + 1);
	index->offset = index->name + count + 1;
	index->columns = memcpy(index->offset + count, r->p, left);
	index->names = index->columns + (size_t) count * PHAR_INDEX_COLUMNS * 4;
	index->metadata = index->names + names_size;
	if (count) {
		zend_hash_extend(&phar->manifest, 64, false); /* HT_IS_INITIALIZED() is false for a table that never had an element */
	}

	uint32_t *used = ecalloc(phar->blocks->count + 1, sizeof(*used)), name = 0;
	bool ok = false;
	for (uint32_t i = 0; i < count; i++) {
		const char *start = index->names + name, *end = memchr(start, '\0', names_size - name);
		uint32_t size = phar_index_value(index, i, PHAR_INDEX_SIZE), block = phar_index_value(index, i, PHAR_INDEX_BLOCK);
		uint32_t metadata = phar_index_value(index, i, PHAR_INDEX_METADATA), mtime = phar_index_value(index, i, PHAR_INDEX_MTIME);
		size_t name_len = end ? end - start : 0;
		bool is_dir = name_len && start[name_len - 1] == '/';

		if (name_len <= is_dir || name_len >= MAXPATHLEN) {
			goto done;
		}
		index->name[i] = name;
		index->name[i + 1] = name += name_len + 1;
		index->offset[i] = 0;
		if (i && phar_index_cmp(index, i - 1, start, name_len, false) >= 0) {
			goto done;
		}
		if (size) {
			if (is_dir || block >= phar->blocks->count || size > phar->blocks->block[block].size - used[block]) {
				goto done;
			}
			index->offset[i] = used[block];
			used[block] += size;
		} else if (block) {
			goto done;
		}
		if (metadata && (metadata_size < 4 || metadata - 1 > metadata_size - 4
		 || phar_uint32(index->metadata + metadata - 1) > metadata_size - 4 - (metadata - 1))) {
			goto done;
		}
		phar->max_timestamp = MAX(phar->max_timestamp, mtime);
	}
	if (name != names_size) {
		goto done;
	}
	for (uint32_t i = 0; i < phar->blocks->count; i++) {
		if (used[i] != phar->blocks->block[i].size) {
			goto done;
		}
	}
	/* a file and a directory cannot have the same name */
	for (uint32_t i = 0; i < count; i++) {
		if (index->names[index->name[i + 1] - 2] == '/'
		 && phar_index_find(index, index->names + index->name[i], index->name[i + 1] - index->name[i] - 2, false) != UINT32_MAX) {
			goto done;
		}
	}
	ok = true;
done:
	efree(used);
	return ok;
}

/* Gives a kept archive its place in the current request. */
static void phar_use(phar_archive_data *phar)
{
	uint32_t n = PHAR_G(cached_fp_count)++;

	phar->phar_pos = n;
	phar->is_used = true;
	phar->is_writeable = false;
	PHAR_G(cached_fp) = safe_erealloc(PHAR_G(cached_fp), n + 1, sizeof(phar_entry_fp), 0);
	memset(&PHAR_G(cached_fp)[n], 0, sizeof(phar_entry_fp));
	PHAR_G(cached_fp)[n].manifest = ecalloc((phar->index ? phar->index->files : zend_hash_num_elements(&phar->manifest)) + 1, sizeof(phar_entry_fp_info));
	zend_hash_update_ptr(&PHAR_G(phar_fname_map), phar->fname, phar);
	if (!phar->is_temporary_alias) {
		zend_hash_str_update_ptr(&PHAR_G(phar_alias_map), phar->alias, phar->alias_len, phar);
	}
}

/* An archive whose index an earlier request of this process has read. */
phar_archive_data *phar_get_kept(const char *path, size_t path_len)
{
	phar_archive_data *phar = zend_hash_str_find_ptr(&PHAR_G(kept), path, path_len);
	zend_stat_t sb;

	/* used, but not found by its name: this request has changed it */
	if (!phar || phar->is_used || php_check_open_basedir_ex(path, false)) {
		return NULL;
	}
	const zend_stat_t *old = &phar->blocks->sb;
	if (VCWD_STAT(path, &sb) != 0 || sb.st_ino != old->st_ino || sb.st_dev != old->st_dev
	 || sb.st_size != old->st_size || sb.st_mtime != old->st_mtime) {
		zend_hash_str_del(&PHAR_G(kept), path, path_len);
		return NULL;
	}
	if (!phar->is_temporary_alias && zend_hash_str_exists(&PHAR_G(phar_alias_map), phar->alias, phar->alias_len)) {
		return NULL; /* reading the archive again handles the conflict */
	}
	phar_use(phar);
	return phar;
}

/* Reads an archive of version 2. header is what follows the length field. Closes fp on failure. */
zend_result phar_parse_blocks(php_stream *fp, const char *fname, size_t fname_len, const char *alias, size_t alias_len, zend_long halt_offset,
	const char *header, uint32_t header_len, phar_archive_data **pphar, uint32_t compression, char **error)
{
	zend_off_t sig_start = halt_offset + 4 + header_len;
	phar_reader r = { header + PHAR2_HEADER_LEN - 4, header + header_len, true };
	uint32_t index_size = phar_get_uint32(&r);
	char sig_head[8], *sig = NULL, *index = NULL, *signature = NULL, *reason = NULL;
	size_t signature_len = 0;
	php_stream_statbuf ssb;
	phar_archive_data *phar = NULL;
	int fd = -1;

	if (!r.ok || memcmp(header + 6, "\0\0\0\0", 4) != 0 || !index_size || index_size > PHAR_MAX_INDEX
	 || php_stream_stat(fp, &ssb) != 0
	 || php_stream_seek(fp, sig_start, SEEK_SET) != 0
	 || php_stream_read(fp, sig_head, sizeof(sig_head)) != sizeof(sig_head)) {
		goto fail;
	}
	phar_reader s = { sig_head, sig_head + sizeof(sig_head), true };
	uint32_t sig_type = phar_get_uint32(&s), sig_len = phar_get_uint32(&s);
	if (sig_type == PHAR_SIG_SHA256 ? sig_len != 32 : sig_type == PHAR_SIG_SHA512 ? sig_len != 64
	 : (sig_type != PHAR_SIG_OPENSSL_SHA256 && sig_type != PHAR_SIG_OPENSSL_SHA512) || sig_len > 65536) {
		goto fail;
	}
	sig = emalloc(sig_len + 1);
	if (php_stream_read(fp, sig, sig_len) != (ssize_t) sig_len
	 || phar_verify_signature(fp, sig_start, sig_type, sig, sig_len, fname, &signature, &signature_len, &reason) != SUCCESS) {
		goto fail;
	}
	index = emalloc(index_size);
	if (!phar_unpack(index, index_size, r.p, r.end - r.p)) {
		goto fail;
	}

	/* Keep the index for the next requests, unless this process can write to archives. */
	bool keep = !PHAR_G(persist) && PHAR_G(readonly) && !alias && compression == PHAR_FILE_COMPRESSED_NONE
		&& php_stream_is(fp, PHP_STREAM_IS_STDIO) && !zend_hash_str_exists(&PHAR_G(kept), fname, fname_len)
		&& zend_hash_num_elements(&PHAR_G(kept)) < PHAR_MAX_KEPT;
#ifndef PHP_WIN32
	if (keep) {
		fd = php_stream_cast(fp, PHP_STREAM_AS_FD, (void **) &fd, 0) == SUCCESS ? fcntl(fd, F_DUPFD_CLOEXEC, 3) : -1;
	}
#endif
	phar_request_initialize();
	bool persistent = keep || PHAR_G(persist);
	phar = pecalloc(1, sizeof(*phar), persistent);
	phar->is_persistent = persistent;
	phar->is_kept = keep;
	zend_hash_init(&phar->manifest, 0, zend_get_hash_value, destroy_phar_manifest_entry, persistent);
	zend_hash_init(&phar->mounted_dirs, 5, zend_get_hash_value, NULL, persistent);
	zend_hash_init(&phar->virtual_dirs, 64, zend_get_hash_value, NULL, persistent);
	phar->fname = zend_string_init(fname, fname_len, persistent);
	if (persistent) {
		GC_MAKE_PERSISTENT_LOCAL(phar->fname);
	}
#ifdef PHP_WIN32
	phar_unixify_path_separators(ZSTR_VAL(phar->fname), fname_len);
#endif
	phar_reader i = { index, index + index_size, true };
	if (!phar_read_index(phar, &i, sig_start + sizeof(sig_head) + sig_len, ssb.sb.st_size)) {
		goto fail;
	}
	phar->blocks->fd = fd;
	phar->blocks->sb = ssb.sb;
	fd = -1;

	const char *slash = strrchr(ZSTR_VAL(phar->fname), '/');
	const char *name = slash ? slash + 1 : ZSTR_VAL(phar->fname);
	phar->ext = *name ? strchr(name + 1, '.') : NULL;
	phar->ext_len = phar->ext ? ZSTR_VAL(phar->fname) + ZSTR_LEN(phar->fname) - phar->ext : 0;
	strcpy(phar->version, "2.0.0");
	phar->halt_offset = halt_offset;
	phar->flags = PHAR_HDR_SIGNATURE | compression;
	phar->sig_flags = sig_type;
	phar->sig_len = signature_len;
	if (persistent) {
		phar->signature = pestrndup(signature, signature_len, true);
		efree(signature);
	} else {
		phar->signature = signature;
	}
	signature = NULL;

	/* the same rules as in version 1 */
	if (phar->alias && alias && (alias_len != phar->alias_len || memcmp(alias, phar->alias, alias_len) != 0)) {
		spprintf(&reason, 0, "cannot load phar \"%s\" with implicit alias \"%s\" under different alias \"%s\"", fname, phar->alias, alias);
		goto fail;
	}
	phar->is_temporary_alias = !phar->alias;
	if (!phar->alias) {
		phar->alias = alias ? pestrndup(alias, alias_len, persistent) : pestrndup(fname, fname_len, persistent);
		phar->alias_len = alias ? alias_len : fname_len;
	}
	if (alias || !phar->is_temporary_alias) {
		phar_archive_data *other = zend_hash_str_find_ptr(&PHAR_G(phar_alias_map), phar->alias, phar->alias_len);
		if (!phar_validate_alias(phar->alias, phar->alias_len)) {
			spprintf(&reason, 0, "Cannot open archive \"%s\", invalid alias", fname);
			goto fail;
		}
		if (other && phar_free_alias(other) != SUCCESS) {
			spprintf(&reason, 0, "Cannot open archive \"%s\", alias is already in use by existing archive", fname);
			goto fail;
		}
	}

	if (keep) {
		php_stream_close(fp);
		zend_hash_update_ptr(&PHAR_G(kept), phar->fname, phar);
		phar_use(phar);
	} else {
		phar->fp = fp;
		if (alias || !phar->is_temporary_alias) {
			zend_hash_str_add_ptr(&PHAR_G(phar_alias_map), phar->alias, phar->alias_len, phar);
		}
		zend_hash_add_ptr(&PHAR_G(phar_fname_map), phar->fname, phar);
	}
	efree(index);
	efree(sig);
	if (pphar) {
		*pphar = phar;
	}
	return SUCCESS;

fail:
	if (error) {
		if (reason) {
			*error = reason;
			reason = NULL;
		} else {
			spprintf(error, 0, "internal corruption of phar \"%s\"", fname);
		}
	}
	if (reason) {
		efree(reason);
	}
	if (phar) {
		phar_destroy_phar_data(phar);
	}
#ifndef PHP_WIN32
	if (fd >= 0) {
		close(fd);
	}
#endif
	if (signature) {
		efree(signature);
	}
	if (index) {
		efree(index);
	}
	if (sig) {
		efree(sig);
	}
	php_stream_close(fp);
	return FAILURE;
}
/* }}} */

/* {{{ writing */

static void phar_put_uint32(smart_str *s, uint32_t n)
{
	char b[4] = { (char) n, (char) (n >> 8), (char) (n >> 16), (char) (n >> 24) };
	smart_str_appendl(s, b, sizeof(b));
}

static void phar_put_string(smart_str *s, const char *data, size_t len)
{
	phar_put_uint32(s, len);
	smart_str_appendl(s, data, len);
}

static void phar_put_metadata(smart_str *s, phar_metadata_tracker *tracker)
{
	phar_metadata_tracker_try_ensure_has_serialized_data(tracker, false);
	phar_put_string(s, tracker->str ? ZSTR_VAL(tracker->str) : "", tracker->str ? ZSTR_LEN(tracker->str) : 0);
}

static bool phar_pack(ZSTD_CCtx *cctx, smart_str *out, const char *data, size_t size)
{
	size_t bound = ZSTD_compressBound(size);

	smart_str_alloc(out, bound, false);
	size_t n = ZSTD_compress2(cctx, ZSTR_VAL(out->s) + ZSTR_LEN(out->s), bound, data, size);
	if (ZSTD_isError(n)) {
		return false;
	}
	ZSTR_LEN(out->s) += n;
	return true;
}

typedef struct {
	phar_entry_info *entry;
	uint32_t block, offset, size, crc32;
} phar_place;

static int phar_place_cmp(const void *a, const void *b)
{
	const phar_entry_info *x = ((const phar_place *) a)->entry, *y = ((const phar_place *) b)->entry;
	/* PHP files come first and share blocks, because similar code compresses well together and OPcache reads it only once.
	 * Other files can be read in each request, so every one gets its own block. */
	bool x_php = zend_string_ends_with_literal_ci(x->filename, ".php"), y_php = zend_string_ends_with_literal_ci(y->filename, ".php");
	return x_php != y_php ? y_php - x_php : zend_binary_strcmp(ZSTR_VAL(x->filename), ZSTR_LEN(x->filename), ZSTR_VAL(y->filename), ZSTR_LEN(y->filename));
}

/* The order of the index: by name, with a slash behind a directory. */
static int phar_place_name_cmp(const void *a, const void *b)
{
	const phar_entry_info *x = ((const phar_place *) a)->entry, *y = ((const phar_place *) b)->entry;
	size_t x_len = ZSTR_LEN(x->filename), y_len = ZSTR_LEN(y->filename), len = MIN(x_len, y_len);
	int c = memcmp(ZSTR_VAL(x->filename), ZSTR_VAL(y->filename), len);

	if (c) {
		return c;
	}
	int x_next = x_len > len ? (unsigned char) ZSTR_VAL(x->filename)[len] : x->is_dir ? '/' : -1;
	int y_next = y_len > len ? (unsigned char) ZSTR_VAL(y->filename)[len] : y->is_dir ? '/' : -1;
	return x_next != y_next ? x_next - y_next : (x_len > len) - (y_len > len);
}

/* Writes everything after the stub to fp. */
zend_result phar_write_blocks(phar_archive_data *phar, php_stream *fp, char **error)
{
	uint32_t count = 0, blocks = 0, mtime = (uint32_t) time(NULL);
	phar_entry_info *entry;
	phar_place *place = safe_emalloc(zend_hash_num_elements(phar_manifest(phar)), sizeof(*place), 1);
	smart_str raw = {0}, data = {0}, block_index = {0}, index = {0}, header = {0}, names = {0}, metadata = {0}, column[PHAR_INDEX_COLUMNS] = {0};
	zend_result result = FAILURE;
	ZSTD_CCtx *cctx = ZSTD_createCCtx();

	ZSTD_CCtx_setParameter(cctx, ZSTD_c_compressionLevel, ZSTD_maxCLevel());
	if (!phar->sig_flags) {
		phar->sig_flags = PHAR_SIG_SHA256;
	} else if (phar->sig_flags != PHAR_SIG_SHA256 && phar->sig_flags != PHAR_SIG_SHA512
			&& phar->sig_flags != PHAR_SIG_OPENSSL_SHA256 && phar->sig_flags != PHAR_SIG_OPENSSL_SHA512) {
		*error = estrdup("MD5 and SHA-1 signatures cannot be used with Phar::ZSTD");
		goto done;
	}

	ZEND_HASH_MAP_FOREACH_PTR(phar_manifest(phar), entry) {
		if (!entry->is_deleted && !entry->is_mounted) {
			place[count++] = (phar_place) { .entry = entry };
			phar_add_virtual_dirs(phar, ZSTR_VAL(entry->filename), ZSTR_LEN(entry->filename));
		}
	} ZEND_HASH_FOREACH_END();
	qsort(place, count, sizeof(*place), phar_place_cmp);

	for (uint32_t i = 0; i < count; i++) {
		size_t offset = raw.s ? ZSTR_LEN(raw.s) : 0;
		bool php = zend_string_ends_with_literal_ci(place[i].entry->filename, ".php");
		if (!place[i].entry->is_dir) {
			zend_string *contents = phar_read_entry(place[i].entry, error);
			if (!contents) {
				goto done;
			}
			place[i].block = blocks;
			place[i].offset = offset;
			place[i].size = ZSTR_LEN(contents);
			uint32_t crc = php_crc32_bulk_init();
			crc = php_crc32_bulk_update(crc, ZSTR_VAL(contents), ZSTR_LEN(contents));
			place[i].crc32 = php_crc32_bulk_end(crc);
			smart_str_append(&raw, contents);
			zend_string_release(contents);
		}
		size_t size = raw.s ? ZSTR_LEN(raw.s) : 0;
		bool php_next = i + 1 < count && zend_string_ends_with_literal_ci(place[i + 1].entry->filename, ".php");
		if (size && (!php || !php_next || size >= PHAR_BLOCK_SIZE)) {
			size_t start = data.s ? ZSTR_LEN(data.s) : 0;
			unsigned char digest[32];
			if (size > INT32_MAX || !phar_pack(cctx, &data, ZSTR_VAL(raw.s), size)) {
				spprintf(error, 0, "unable to compress file \"%s\" to new phar \"%s\"", ZSTR_VAL(place[i].entry->filename), ZSTR_VAL(phar->fname));
				goto done;
			}
			phar_sha256(digest, ZSTR_VAL(data.s) + start, ZSTR_LEN(data.s) - start);
			phar_put_uint32(&block_index, ZSTR_LEN(data.s) - start);
			phar_put_uint32(&block_index, size);
			smart_str_appendl(&block_index, (char *) digest, sizeof(digest));
			ZSTR_LEN(raw.s) = 0;
			blocks++;
		}
	}

	phar_put_string(&index, phar->alias, phar->is_temporary_alias ? 0 : phar->alias_len);
	phar_put_metadata(&index, &phar->metadata_tracker);
	phar_put_uint32(&index, blocks);
	smart_str_append_smart_str(&index, &block_index);
	qsort(place, count, sizeof(*place), phar_place_name_cmp);
	for (uint32_t i = 0; i < count; i++) {
		entry = place[i].entry;
		phar_put_uint32(&column[PHAR_INDEX_BLOCK], place[i].size ? place[i].block : 0);
		phar_put_uint32(&column[PHAR_INDEX_SIZE], place[i].size);
		phar_put_uint32(&column[PHAR_INDEX_MTIME], mtime);
		phar_put_uint32(&column[PHAR_INDEX_PERMS], entry->flags & PHAR_ENT_PERM_MASK);
		phar_put_uint32(&column[PHAR_INDEX_METADATA], phar_metadata_tracker_has_data(&entry->metadata_tracker, false) ? 1 + (metadata.s ? ZSTR_LEN(metadata.s) : 0) : 0);
		if (phar_metadata_tracker_has_data(&entry->metadata_tracker, false)) {
			phar_put_metadata(&metadata, &entry->metadata_tracker);
		}
		smart_str_append(&names, entry->filename);
		if (entry->is_dir) {
			smart_str_appendc(&names, '/');
		}
		smart_str_appendc(&names, '\0');
	}
	phar_put_uint32(&index, count);
	phar_put_uint32(&index, names.s ? ZSTR_LEN(names.s) : 0);
	phar_put_uint32(&index, metadata.s ? ZSTR_LEN(metadata.s) : 0);
	for (int i = 0; i < PHAR_INDEX_COLUMNS; i++) {
		smart_str_append_smart_str(&index, &column[i]);
	}
	smart_str_append_smart_str(&index, &names);
	smart_str_append_smart_str(&index, &metadata);

	smart_str packed = {0};
	bool ok = ZSTR_LEN(index.s) <= PHAR_MAX_INDEX && phar_pack(cctx, &packed, ZSTR_VAL(index.s), ZSTR_LEN(index.s));
	if (ok) {
		phar_put_uint32(&header, PHAR2_HEADER_LEN + ZSTR_LEN(packed.s));
		phar_put_uint32(&header, 0);
		smart_str_appendl(&header, "\x20\x00", 2);
		phar_put_uint32(&header, 0);
		phar_put_uint32(&header, ZSTR_LEN(index.s));
		smart_str_append_smart_str(&header, &packed);
		ok = php_stream_write(fp, ZSTR_VAL(header.s), ZSTR_LEN(header.s)) == (ssize_t) ZSTR_LEN(header.s);
	}
	smart_str_free(&packed);
	if (!ok) {
		spprintf(error, 0, "unable to write manifest of new phar \"%s\"", ZSTR_VAL(phar->fname));
		goto done;
	}

	char *reason = NULL;
	zend_string *signature = phar_create_signature(phar, fp, &reason);
	if (!signature) {
		spprintf(error, 0, "phar error: unable to write signature: %s", reason);
		efree(reason);
		goto done;
	}
	php_stream_seek(fp, 0, SEEK_END);
	ZSTR_LEN(header.s) = 0;
	phar_put_uint32(&header, phar->sig_flags);
	phar_put_string(&header, ZSTR_VAL(signature), ZSTR_LEN(signature));
	zend_string_release(signature);
	if (php_stream_write(fp, ZSTR_VAL(header.s), ZSTR_LEN(header.s)) != (ssize_t) ZSTR_LEN(header.s)
	 || (data.s && php_stream_write(fp, ZSTR_VAL(data.s), ZSTR_LEN(data.s)) != (ssize_t) ZSTR_LEN(data.s))) {
		spprintf(error, 0, "unable to write contents of new phar \"%s\"", ZSTR_VAL(phar->fname));
		goto done;
	}

	/* from here on, the files are read from the new archive */
	zend_off_t offset = php_stream_tell(fp) - (data.s ? ZSTR_LEN(data.s) : 0);
	if (phar->blocks) {
		phar_blocks_free(phar->blocks, false);
	}
	phar->blocks = safe_emalloc(blocks, sizeof(phar_block), sizeof(phar_blocks));
	phar->blocks->fd = -1;
	phar->blocks->count = blocks;
	phar_reader r = { NULL, NULL, true };
	if (block_index.s) {
		r.p = ZSTR_VAL(block_index.s);
		r.end = r.p + ZSTR_LEN(block_index.s);
	}
	for (uint32_t i = 0; i < blocks; i++) {
		phar_block *b = &phar->blocks->block[i];
		b->offset = offset;
		b->packed = phar_get_uint32(&r);
		b->size = phar_get_uint32(&r);
		memcpy(b->sha256, phar_get_bytes(&r, 32), 32);
		offset += b->packed;
	}
	for (uint32_t i = 0; i < count; i++) {
		entry = place[i].entry;
		if (entry->fp_type == PHAR_MOD) {
			/* a stream that is still open closes it */
			if (entry->fp_refcount == 0 && entry->fp && entry->fp != phar->fp && entry->fp != phar->ufp) {
				php_stream_close(entry->fp);
			}
			entry->fp = NULL;
		}
		entry->fp_type = PHAR_FP;
		entry->is_modified = false;
		entry->timestamp = mtime;
		entry->flags &= ~PHAR_ENT_COMPRESSION_MASK;
		if (entry->is_dir) {
			continue;
		}
		entry->flags |= PHAR_ENT_COMPRESSED_ZSTD;
		entry->in_block = true;
		entry->old_flags = entry->flags;
		entry->header_offset = place[i].block;
		entry->offset = entry->offset_abs = place[i].offset;
		entry->uncompressed_filesize = entry->compressed_filesize = place[i].size;
		entry->crc32 = place[i].crc32;
		entry->is_crc_checked = true;
	}
	strcpy(phar->version, "2.0.0");
	result = SUCCESS;

done:
	ZSTD_freeCCtx(cctx);
	smart_str_free(&raw);
	smart_str_free(&data);
	smart_str_free(&block_index);
	smart_str_free(&index);
	smart_str_free(&header);
	smart_str_free(&names);
	smart_str_free(&metadata);
	for (int i = 0; i < PHAR_INDEX_COLUMNS; i++) {
		smart_str_free(&column[i]);
	}
	efree(place);
	return result;
}
/* }}} */
#endif
