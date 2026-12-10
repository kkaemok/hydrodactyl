import { dirname, join } from 'pathe';
import { useEffect, useState } from 'react';
import { httpErrorToHuman } from '@/api/http';
import createDirectory from '@/api/server/files/createDirectory';
import loadDirectory, { type FileObject } from '@/api/server/files/loadDirectory';
import renameFiles from '@/api/server/files/renameFiles';
import Modal, { type RequiredModalProps } from '@/components/elements/Modal';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/i18n/I18nProvider';
import useFileManagerSwr from '@/plugins/useFileManagerSwr';
import { usePermissions } from '@/plugins/usePermissions';
import { ServerContext } from '@/state/server';

type Props = RequiredModalProps & { files: string[] };

const absolute = (path: string) => join('/', path);
const relative = (path: string) => absolute(path).slice(1);
const validName = (name: string) =>
    name.length > 0 &&
    name !== '.' &&
    name !== '..' &&
    !name.includes('/') &&
    !name.includes('\\') &&
    !name.includes('\0');

const MoveFileModal = ({ files, ...props }: Props) => {
    const { t } = useTranslation();
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const directory = ServerContext.useStoreState((state) => state.files.directory);
    const setSelectedFiles = ServerContext.useStoreActions((actions) => actions.files.setSelectedFiles);
    const [canCreate] = usePermissions('file.create');
    const { mutate } = useFileManagerSwr();
    const [source] = useState(() => absolute(directory));
    const [selection] = useState(() => [...new Set(files)]);
    const [destination, setDestination] = useState(source);
    const [listing, setListing] = useState<{ path: string; entries: FileObject[] } | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [folderName, setFolderName] = useState('');
    const [revision, setRevision] = useState(0);

    // biome-ignore lint/correctness/useExhaustiveDependencies: revision triggers an explicit directory refresh
    useEffect(() => {
        let active = true;
        loadDirectory(uuid, destination)
            .then((entries) => {
                if (active) setListing({ path: destination, entries });
            })
            .catch((err) => {
                if (active) setError(httpErrorToHuman(err));
            });
        return () => {
            active = false;
        };
    }, [uuid, destination, revision]);

    const entries = listing?.path === destination ? listing.entries : null;
    const selectedPaths = selection.map((name) => join(source, name));
    const invalidDestination =
        destination === source ||
        selectedPaths.some((path) => destination === path || destination.startsWith(`${path}/`));
    const conflict = entries?.some((entry) => selection.includes(entry.name)) ?? false;
    const navigate = (path: string) => {
        setError('');
        setListing(null);
        setDestination(absolute(path));
    };

    const makeFolder = async () => {
        if (!canCreate || !validName(folderName) || busy) return;
        setBusy(true);
        setError('');
        try {
            await createDirectory(uuid, destination, folderName);
            const next = join(destination, folderName);
            setFolderName('');
            navigate(next);
        } catch (err) {
            setError(httpErrorToHuman(err as Error));
        } finally {
            setBusy(false);
        }
    };

    const move = async () => {
        if (busy || !entries || invalidDestination || conflict || !selection.every(validName)) return;
        setBusy(true);
        setError('');
        try {
            const latest = await loadDirectory(uuid, destination);
            if (latest.some((entry) => selection.includes(entry.name))) {
                setListing({ path: destination, entries: latest });
                throw new Error(t('ui.server.files.move_conflict'));
            }
            // Both paths are relative to the server root. Never use ../ to escape the current directory.
            await renameFiles(
                uuid,
                '/',
                selection.map((name) => ({
                    from: relative(join(source, name)),
                    to: relative(join(destination, name)),
                })),
            );
            setSelectedFiles([]);
            await mutate();
            props.onDismissed();
        } catch (err) {
            setError(httpErrorToHuman(err as Error));
            void mutate();
        } finally {
            setBusy(false);
        }
    };

    const folders = entries
        ?.filter((entry) => !entry.isFile && !entry.isSymlink)
        .sort((a, b) => a.name.localeCompare(b.name));
    return (
        <Modal {...props} title={t('ui.server.files.moving_title')} dismissable={!busy} showSpinnerOverlay={busy}>
            <div className='w-full space-y-3'>
                <p className='text-sm text-zinc-400'>{selection.join(', ')}</p>
                <p className='text-sm break-all'>
                    {t('ui.server.files.move_destination')}: {destination}
                </p>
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
                    <Button
                        variant='secondary'
                        disabled={busy}
                        onClick={() => {
                            setError('');
                            setListing(null);
                            setRevision((value) => value + 1);
                        }}
                    >
                        {t('ui.server.files.move_retry')}
                    </Button>
                </div>
                <div className='max-h-56 overflow-y-auto rounded border border-zinc-700'>
                    {folders?.map((folder) => (
                        <button
                            key={folder.name}
                            type='button'
                            disabled={busy}
                            className='block w-full px-3 py-2 text-left hover:bg-zinc-800 break-all'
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
                {canCreate && (
                    <div className='flex gap-2'>
                        <input
                            className='min-w-0 flex-1 rounded border border-zinc-700 bg-transparent px-3 py-2'
                            aria-label={t('ui.server.files.move_folder_name')}
                            placeholder={t('ui.server.files.move_folder_name')}
                            value={folderName}
                            disabled={busy}
                            onChange={(event) => setFolderName(event.target.value)}
                        />
                        <Button
                            variant='secondary'
                            disabled={busy || !validName(folderName) || !entries}
                            onClick={makeFolder}
                        >
                            {t('ui.common.create')}
                        </Button>
                    </div>
                )}
                {invalidDestination && (
                    <p className='text-sm text-zinc-400'>{t('ui.server.files.move_invalid_destination')}</p>
                )}
                {!invalidDestination && conflict && (
                    <p className='text-sm text-red-400'>{t('ui.server.files.move_conflict')}</p>
                )}
                {error && (
                    <p role='alert' className='text-sm text-red-400'>
                        {error}
                    </p>
                )}
                <div className='flex justify-end gap-2'>
                    <Button variant='secondary' disabled={busy} onClick={props.onDismissed}>
                        {t('ui.common.cancel')}
                    </Button>
                    <Button
                        variant='attention'
                        disabled={busy || !entries || invalidDestination || conflict || !selection.every(validName)}
                        onClick={move}
                    >
                        {t('ui.server.files.move_here')}
                    </Button>
                </div>
            </div>
        </Modal>
    );
};

export default MoveFileModal;
