import { dirname, join } from 'pathe';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import getServers from '@/api/getServers';
import http, { httpErrorToHuman } from '@/api/http';
import type { FileObject } from '@/api/server/files/loadDirectory';
import type { Server } from '@/api/server/getServer';
import { rawDataToFileObject } from '@/api/transformers';
import Modal, { type RequiredModalProps } from '@/components/elements/Modal';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/i18n/I18nProvider';
import { ServerContext } from '@/state/server';

type Props = RequiredModalProps & { file: FileObject };
const MAX_BYTES = 64 * 1024 * 1024;
const absolute = (path: string) => join('/', path).replace(/\/+$/, '') || '/';

const CrossServerCopyModal = ({ file, ...props }: Props) => {
    const { t } = useTranslation();
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const directory = ServerContext.useStoreState((state) => state.files.directory);
    const [source] = useState(() => absolute(directory));
    const [servers, setServers] = useState<Server[]>([]);
    const [page, setPage] = useState(1);
    const [totalPages, setTotalPages] = useState(1);
    const [target, setTarget] = useState('');
    const [destination, setDestination] = useState('/');
    const [listing, setListing] = useState<{ key: string; files: FileObject[] } | null>(null);
    const [busy, setBusy] = useState(false);
    const [listError, setListError] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        let active = true;
        getServers({ page })
            .then(({ items, pagination }) => {
                if (active) {
                    setServers(items.filter((server) => server.uuid !== uuid));
                    setTotalPages(pagination.totalPages);
                }
            })
            .catch((err) => {
                if (active) setListError(httpErrorToHuman(err));
            });
        return () => {
            active = false;
        };
    }, [page, uuid]);

    useEffect(() => {
        if (!target) return;
        let active = true;
        const load = async () => {
            const { data } = await http.get(`/api/client/servers/${target}`);
            const type = data.meta.daemonType;
            const permissions: string[] = data.meta.user_permissions ?? [];
            const required = ['file.read', 'file.read-content', 'file.create', 'file.update'];
            if (!permissions.includes('*') && !required.every((permission) => permissions.includes(permission))) {
                throw new Error(t('ui.server.files.cross_copy_permissions'));
            }
            if (!['wings', 'elytra', 'calagopus'].includes(type)) throw new Error('Unsupported daemon type.');
            // The selected server must never change the global daemon type of the source.
            const response = await http.get(`/api/client/servers/${type}/${target}/files/list`, {
                params: { directory: destination },
            });
            if (active) {
                setListing({
                    key: `${target}:${destination}`,
                    files: (response.data.data || []).map(rawDataToFileObject),
                });
            }
        };
        void load().catch((err) => {
            if (active) setError(httpErrorToHuman(err));
        });
        return () => {
            active = false;
        };
    }, [target, destination, t]);

    const entries = listing?.key === `${target}:${destination}` ? listing.files : null;
    const conflict = entries?.some((entry) => entry.name === file.name) ?? false;
    const folders = entries
        ?.filter((entry) => !entry.isFile && !entry.isSymlink)
        .sort((a, b) => a.name.localeCompare(b.name));
    const selectTarget = (value: string) => {
        setTarget(value);
        setDestination('/');
        setListing(null);
        setError('');
    };
    const navigate = (path: string) => {
        setListing(null);
        setError('');
        setDestination(absolute(path));
    };
    const copy = async () => {
        if (!uuid || !target || !entries || conflict || busy || file.size > MAX_BYTES) return;
        setBusy(true);
        setError('');
        try {
            await http.post(
                `/api/client/servers/${uuid}/files/cross-server-copy`,
                { target, source_directory: source, destination_directory: destination, name: file.name },
                { timeout: 180000 },
            );
            toast.success(t('ui.server.files.cross_copy_success'));
            props.onDismissed();
        } catch (err) {
            setError(httpErrorToHuman(err as Error));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Modal {...props} title={t('ui.server.files.cross_copy_title')} dismissable={!busy} showSpinnerOverlay={busy}>
            <div className='w-full space-y-3'>
                <p className='break-all text-sm'>{file.name}</p>
                <p className='text-sm text-zinc-400'>{t('ui.server.files.cross_copy_notice')}</p>
                <select
                    aria-label={t('ui.server.files.cross_copy_target')}
                    className='w-full rounded border border-zinc-700 bg-bg-raised px-3 py-2'
                    value={target}
                    disabled={busy}
                    onChange={(event) => selectTarget(event.target.value)}
                >
                    <option value=''>{t('ui.server.files.cross_copy_select')}</option>
                    {servers.map((server) => (
                        <option key={server.uuid} value={server.uuid}>
                            {server.name}
                        </option>
                    ))}
                </select>
                {servers.length === 0 && <p className='text-sm'>{t('ui.server.files.cross_copy_no_targets')}</p>}
                {totalPages > 1 && (
                    <div className='flex items-center gap-2'>
                        <Button
                            variant='secondary'
                            disabled={busy || page <= 1}
                            onClick={() => {
                                selectTarget('');
                                setServers([]);
                                setListError('');
                                setPage(page - 1);
                            }}
                        >
                            ‹
                        </Button>
                        <span>{page} / {totalPages}</span>
                        <Button
                            variant='secondary'
                            disabled={busy || page >= totalPages}
                            onClick={() => {
                                selectTarget('');
                                setServers([]);
                                setListError('');
                                setPage(page + 1);
                            }}
                        >
                            ›
                        </Button>
                    </div>
                )}
                {listError && <p role='alert' className='text-sm text-red-400'>{listError}</p>}
                {target && (
                    <>
                        <p className='break-all text-sm'>{t('ui.server.files.move_destination')}: {destination}</p>
                        <div className='flex gap-2'>
                            <Button variant='secondary' disabled={busy || destination === '/'} onClick={() => navigate('/')}>
                                /
                            </Button>
                            <Button
                                variant='secondary'
                                disabled={busy || destination === '/'}
                                onClick={() => navigate(dirname(destination))}
                            >
                                {t('ui.server.files.move_parent')}
                            </Button>
                        </div>
                        <div className='max-h-56 overflow-y-auto rounded border border-zinc-700'>
                            {folders?.map((folder) => (
                                <button
                                    key={folder.name}
                                    type='button'
                                    disabled={busy}
                                    className='block w-full break-all px-3 py-2 text-left hover:bg-zinc-800'
                                    onClick={() => navigate(join(destination, folder.name))}
                                >
                                    {folder.name}/
                                </button>
                            ))}
                            {folders?.length === 0 && (
                                <p className='p-3 text-sm text-zinc-400'>{t('ui.server.files.move_no_folders')}</p>
                            )}
                            {!entries && !error && <p className='p-3 text-sm'>…</p>}
                        </div>
                    </>
                )}
                {conflict && <p className='text-sm text-red-400'>{t('ui.server.files.move_conflict')}</p>}
                {file.size > MAX_BYTES && <p className='text-sm text-red-400'>{t('ui.server.files.cross_copy_size')}</p>}
                {error && <p role='alert' className='text-sm text-red-400'>{error}</p>}
                <div className='flex justify-end gap-2'>
                    <Button variant='secondary' disabled={busy} onClick={props.onDismissed}>
                        {t('ui.common.cancel')}
                    </Button>
                    <Button
                        variant='attention'
                        disabled={busy || !target || !entries || conflict || file.size > MAX_BYTES}
                        onClick={copy}
                    >
                        {t('ui.server.files.cross_copy_here')}
                    </Button>
                </div>
            </div>
        </Modal>
    );
};

export default CrossServerCopyModal;
