PHP_ARG_ENABLE([phar],
  [for phar archive support],
  [AS_HELP_STRING([--disable-phar],
    [Disable phar support])],
  [yes])

PHP_ARG_WITH([phar-zstd],
  [for zstd support in phar],
  [AS_HELP_STRING([--with-phar-zstd],
    [Support phar archives of version 2, which are compressed with zstd])],
  [no],
  [no])

if test "$PHP_PHAR" != "no"; then
  PHP_NEW_EXTENSION([phar], m4_normalize([
      dirstream.c
      func_interceptors.c
      phar_object.c
      phar_path_check.c
      phar.c
      phar2.c
      stream.c
      tar.c
      util.c
      zip.c
    ]),
    [$ext_shared],,
    [-DZEND_ENABLE_STATIC_TSRMLS_CACHE=1])

  if test "$PHP_PHAR_ZSTD" != "no"; then
    PKG_CHECK_MODULES([ZSTD], [libzstd >= 1.4.0])
    PHP_EVAL_INCLINE([$ZSTD_CFLAGS])
    PHP_EVAL_LIBLINE([$ZSTD_LIBS], [PHAR_SHARED_LIBADD])
    PHP_SUBST([PHAR_SHARED_LIBADD])
    AC_DEFINE([HAVE_PHAR_ZSTD], [1],
      [Define to 1 if phar has zstd support.])
  fi

  AC_MSG_CHECKING([for phar openssl support])
  AS_VAR_IF([PHP_OPENSSL_SHARED], [yes],
    [AC_MSG_RESULT([no (shared openssl)])],
    [AS_VAR_IF([PHP_OPENSSL], [yes], [
      AC_MSG_RESULT([yes])
      AC_DEFINE([PHAR_HAVE_OPENSSL], [1],
        [Define to 1 if phar extension has native OpenSSL support.])
    ], [AC_MSG_RESULT([no])])])

  PHP_ADD_EXTENSION_DEP(phar, hash)
  PHP_ADD_EXTENSION_DEP(phar, spl)
  PHP_ADD_MAKEFILE_FRAGMENT

  AC_CONFIG_FILES([
    $ext_dir/phar.1
    $ext_dir/phar.phar.1
  ])
fi
