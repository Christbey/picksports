"""Shared tar-header admission before stdlib dispatch, including security-backported parsers."""
import tarfile


class BoundedRuntimeTarInfo(tarfile.TarInfo):
    extended_error = 'runtime_archive_extended_header_budget'

    def _proc_member(self, archive):
        # Newer security backports bypass public frombuf overrides via _frombuf.
        extensions = [tarfile.XHDTYPE, tarfile.XGLTYPE, tarfile.GNUTYPE_LONGNAME, tarfile.GNUTYPE_LONGLINK]
        if self.type in extensions:
            if not 0 <= self.size <= 65536:
                raise ValueError(self.extended_error)
        elif self.type not in [tarfile.REGTYPE, tarfile.AREGTYPE, tarfile.DIRTYPE, tarfile.SYMTYPE]:
            raise ValueError('runtime_tar_member_type_unsupported')
        return super()._proc_member(archive)

    # PAX sparse keys can invoke these before the resulting member reaches the inspector.
    # The producer never writes sparse metadata, and parsing its maps is unnecessary.
    def _proc_gnusparse_00(self, *args, **kwargs):
        raise ValueError('runtime_tar_sparse_members_unsupported')

    def _proc_gnusparse_01(self, *args, **kwargs):
        raise ValueError('runtime_tar_sparse_members_unsupported')

    def _proc_gnusparse_10(self, *args, **kwargs):
        raise ValueError('runtime_tar_sparse_members_unsupported')
