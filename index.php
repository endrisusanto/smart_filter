<?php
// --- 1. KONFIGURASI DATABASE MYSQL (WAJIB DIISI) ---
$db_host = 'localhost';
$db_name = 'gba_auto'; // Pastikan nama database ini benar
$db_user = 'root';
$db_pass = '';

// --- 2. KONEKSI DATABASE ---
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Koneksi ke database gagal: " . $e->getMessage());
}

// --- 3. DEFINISI FUNGSI HELPER ---
function display_value($value) {
    if ($value === null || trim($value) === '') { return '-'; }
    return htmlspecialchars($value);
}
function parse_request_list($data) {
    $allowed_keywords = ['SMR', 'Normal', 'SKU'];
    $ap_map = [];
    $lines = explode("\n", str_replace("\r", "", $data));
    for ($i = 1; $i < count($lines); $i++) {
        $line = trim($lines[$i]); if (empty($line)) continue;
        $row = str_getcsv($line, ';');
        $request_type_full = isset($row[2]) ? trim($row[2]) : '';
        foreach ($allowed_keywords as $keyword) {
            if (strpos($request_type_full, $keyword) !== false) {
                $ap_version = isset($row[4]) ? trim($row[4]) : '';
                if (!empty($ap_version)) { $ap_map[$ap_version] = $keyword; }
                break; 
            }
        }
    }
    return $ap_map;
}
function parse_summary_list($data) {
    $lines = explode("\n", str_replace("\r", "", $data));
    $ap_list = [];
    for ($i = 1; $i < count($lines); $i++) {
        $line = trim($lines[$i]); if (empty($line)) continue;
        $row = explode("\t", $line);
        if (isset($row[3]) && !empty($row[3])) { $ap_list[] = trim($row[3]); }
    }
    return array_unique($ap_list);
}

// --- 4. LOGIC HANDLER UTAMA ---
$notification = '';
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['action'])) {
    switch ($_POST['action']) {
        case 'reset':
            $pdo->exec("TRUNCATE TABLE new_tasks");
            $notification = 'Semua data berhasil direset!';
            break;
        case 'update_task':
            $stmt = $pdo->prepare("UPDATE new_tasks SET qb_user = ?, qb_userdebug = ? WHERE id = ?");
            $stmt->execute([$_POST['qb_user'], $_POST['qb_userdebug'], $_POST['task_id']]);
            $notification = 'Task berhasil diperbarui!';
            break;
        // --- LOGIKA BARU UNTUK MANUAL ENTRY ---
        case 'add_manual':
            header('Content-Type: application/json');
            try {
                // Validasi dasar, pastikan AP diisi
                if (empty($_POST['ap'])) {
                    throw new Exception('AP Version wajib diisi.');
                }

                $stmt = $pdo->prepare(
                    "INSERT INTO new_tasks (model_name, ap, cp, csc, request_type, qb_user, qb_userdebug) VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $_POST['model_name'], $_POST['ap'], $_POST['cp'], $_POST['csc'],
                    $_POST['request_type'], $_POST['qb_user'], $_POST['qb_userdebug']
                ]);
                echo json_encode(['status' => 'success', 'message' => 'Data baru berhasil disimpan!']);
            } catch (PDOException $e) {
                // Tangani error jika AP sudah ada (duplicate entry)
                if ($e->errorInfo[1] == 1062) {
                    echo json_encode(['status' => 'error', 'message' => 'Gagal: AP Version sudah ada di database.']);
                } else {
                    echo json_encode(['status' => 'error', 'message' => 'Gagal menyimpan ke database: ' . $e->getMessage()]);
                }
            } catch (Exception $e) {
                echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
            }
            exit; // Hentikan eksekusi setelah mengirim respon JSON
            
        case 'compare':
            // ... Logika compare tidak berubah ...
            $pdo->exec("TRUNCATE TABLE new_tasks");
            $input_data['request_list'] = trim($_POST['request_list']);
            $input_data['release_list'] = trim($_POST['release_list']);
            $input_data['gba_summary'] = trim($_POST['gba_summary']);
            $request_ap_map = parse_request_list($input_data['request_list']);
            $summary_aps = parse_summary_list($input_data['gba_summary']);
            $release_lines = explode("\n", str_replace("\r", "", $input_data['release_list']));
            $models_data = [];
            for ($i = 1; $i < count($release_lines); $i++) {
                $line = trim($release_lines[$i]); if (empty($line)) continue;
                $row = explode("\t", $line);
                $model_name = $row[0] ?? null;
                if ($model_name) { $models_data[$model_name][] = $row; }
            }
            $filtered_release_list = [];
            foreach ($models_data as $model_name => $rows) {
                $latest_mr = null; $latest_smr = null;
                foreach ($rows as $row) {
                    $ap_version = $row[6] ?? null; if (!$ap_version) continue;
                    if (strpos($ap_version, 'XXU') !== false || strpos($ap_version, 'DXU') !== false) {
                        if ($latest_mr === null || strcmp($ap_version, $latest_mr[6]) > 0) { $latest_mr = $row; }
                    } elseif (strpos($ap_version, 'XXS') !== false || strpos($ap_version, 'DXS') !== false) {
                        if ($latest_smr === null || strcmp($ap_version, $latest_smr[6]) > 0) { $latest_smr = $row; }
                    }
                }
                if ($latest_mr !== null) { $filtered_release_list[] = $latest_mr; }
                if ($latest_smr !== null) { $filtered_release_list[] = $latest_smr; }
            }
            $new_entries_count = 0;
            if (!empty($filtered_release_list)) {
                $stmt_insert = $pdo->prepare(
                    "INSERT IGNORE INTO new_tasks (model_name, ap, cp, csc, request_type) VALUES (?, ?, ?, ?, ?)"
                );
                foreach ($filtered_release_list as $row) {
                    $ap = $row[6];
                    if (array_key_exists($ap, $request_ap_map) && !in_array($ap, $summary_aps)) {
                        $request_type = $request_ap_map[$ap];
                        $stmt_insert->execute([
                            $row[0] ?? '', $ap, $row[8] ?? '', $row[10] ?? '', $request_type
                        ]);
                        if ($stmt_insert->rowCount() > 0) { $new_entries_count++; }
                    }
                }
            }
            $notification = "Filter selesai. Database direset dan {$new_entries_count} task baru berhasil disimpan.";
            break;
    }
}

$all_tasks = $pdo->query("SELECT * FROM new_tasks ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GBA Task Manager</title>
    
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/2.0.7/css/dataTables.tailwindcss.css">
    
    <style>
        .dataTables_wrapper .dataTables_filter input,
        .dataTables_wrapper .dataTables_length select {
            border: 1px solid #d1d5db; padding: 0.5rem; border-radius: 0.375rem;
        }
        .dataTables_wrapper .dataTables_paginate .paginate_button { padding: 0.5em 1em; }
        /* Style untuk input di dalam baris baru */
        .new-row-input {
            width: 100%;
            padding: 4px 8px;
            border: 1px solid #4f46e5;
            border-radius: 4px;
            background-color: #eef2ff;
        }
        .new-row-input:focus {
            outline: none;
            box-shadow: 0 0 0 2px rgba(79, 70, 229, 0.5);
        }
    </style>
</head>
<body class="bg-gray-100 font-sans text-gray-800">

    <div id="toast" class="hidden fixed top-5 right-5 z-50 max-w-sm w-full bg-green-500 text-white p-4 rounded-lg shadow-lg flex items-center justify-between">
        <div class="flex items-center">
            <i class="fas fa-check-circle mr-3 text-xl"></i>
            <span id="toast-message" class="text-sm font-medium"></span>
        </div>
        <button id="toast-close-btn" class="ml-4 p-1 rounded-md hover:bg-green-600 focus:outline-none">
            <i class="fas fa-times"></i>
        </button>
    </div>

    <div class="container mx-auto p-4 sm:p-6 lg:p-8">
        
        <header class="mb-8 text-center">
            <h1 class="text-4xl sm:text-5xl font-bold text-gray-900">GBA Task Manager</h1>
            <p class="mt-2 text-md text-gray-600">Alat bantu untuk memfilter dan mengelola task GBA.</p>
        </header>

        <div class="bg-white p-6 rounded-2xl shadow-lg mb-10">
            <form action="index.php" method="POST">
                <input type="hidden" name="action" value="compare">
                <h2 class="text-xl font-semibold mb-4 border-b pb-2 text-gray-900">1. Timpa & Isi Database dengan Data Baru</h2>
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mt-4">
                    <div><label class="block text-sm font-medium mb-2">Request List</label><textarea name="request_list" rows="8" class="w-full p-3 border border-gray-300 bg-gray-50 rounded-lg shadow-sm focus:ring-2 focus:ring-indigo-500 transition"></textarea></div>
                    <div><label class="block text-sm font-medium mb-2">Release List</label><textarea name="release_list" rows="8" class="w-full p-3 border border-gray-300 bg-gray-50 rounded-lg shadow-sm focus:ring-2 focus:ring-indigo-500 transition"></textarea></div>
                    <div><label class="block text-sm font-medium mb-2">GBA Task Summary</label><textarea name="gba_summary" rows="8" class="w-full p-3 border border-gray-300 bg-gray-50 rounded-lg shadow-sm focus:ring-2 focus:ring-indigo-500 transition"></textarea></div>
                </div>
                <div class="mt-8 text-center">
                    <button type="submit" class="inline-flex items-center justify-center px-8 py-3 bg-indigo-600 text-white font-semibold rounded-lg shadow-md hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 transition">
                        <i class="fa-solid fa-wand-magic-sparkles mr-2"></i> Proses & Timpa Database
                    </button>
                </div>
            </form>
        </div>
        
        <div class="bg-white p-6 rounded-2xl shadow-lg">
            <div class="flex flex-wrap justify-between items-center gap-4 mb-4 border-b pb-2">
                <h2 class="text-xl font-semibold text-gray-900">2. Daftar Task Tersimpan</h2>
                <div class="flex gap-2">
                    <button id="add-row-btn" class="px-4 py-2 bg-blue-600 text-white text-sm font-semibold rounded-lg shadow-md hover:bg-blue-700 transition">
                        <i class="fas fa-plus mr-2"></i>Tambah Baris
                    </button>
                    <button id="copyTableBtn" class="px-4 py-2 bg-green-600 text-white text-sm font-semibold rounded-lg shadow-md hover:bg-green-700 transition">
                        <i class="fas fa-clipboard mr-2"></i>Copy Tabel
                    </button>
                    <form action="index.php" method="POST" onsubmit="return confirm('Apakah Anda yakin ingin menghapus SEMUA data? Aksi ini tidak dapat dibatalkan.');">
                        <input type="hidden" name="action" value="reset">
                        <button type="submit" class="px-4 py-2 bg-red-600 text-white text-sm font-semibold rounded-lg shadow-md hover:bg-red-700 transition">
                            <i class="fas fa-trash-alt mr-2"></i>Reset Semua Data
                        </button>
                    </form>
                </div>
            </div>
             <div class="overflow-x-auto">
                 <table id="tasksTable" class="w-full text-sm">
                    <thead class="text-xs text-gray-700 uppercase bg-gray-50">
                        <tr>
                            <th class="px-4 py-3">Model</th> <th class="px-4 py-3">AP</th> <th class="px-4 py-3">CP</th> <th class="px-4 py-3">CSC</th>
                            <th class="px-4 py-3">Request Type</th> <th class="px-4 py-3">QB User</th> <th class="px-4 py-3">QB Userdebug</th> <th class="px-4 py-3 text-center">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($all_tasks as $task): ?>
                        <tr class="border-b hover:bg-gray-50" data-id="<?= $task['id'] ?>">
                            <td class="px-4 py-2 font-medium text-gray-900"><?= display_value($task['model_name']) ?></td>
                            <td class="px-4 py-2 font-mono"><?= display_value($task['ap']) ?></td>
                            <td class="px-4 py-2 font-mono"><?= display_value($task['cp']) ?></td>
                            <td class="px-4 py-2 font-mono"><?= display_value($task['csc']) ?></td>
                            <td class="px-4 py-2 font-semibold"><?= display_value($task['request_type']) ?></td>
                            <td class="px-4 py-2"><?= display_value($task['qb_user']) ?></td>
                            <td class="px-4 py-2"><?= display_value($task['qb_userdebug']) ?></td>
                            <td class="px-4 py-2 text-center">
                                <button class="text-blue-600 hover:text-blue-800 p-1 edit-btn" title="Edit Task" data-qu="<?= htmlspecialchars($task['qb_user']) ?>" data-qud="<?= htmlspecialchars($task['qb_userdebug']) ?>">
                                    <i class="fas fa-pencil-alt fa-fw"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
             </div>
        </div>
    </div>

    <div id="editModal" class="fixed inset-0 bg-gray-900 bg-opacity-75 overflow-y-auto h-full w-full hidden z-50">
        <div class="relative top-20 mx-auto p-5 border w-full max-w-md shadow-lg rounded-md bg-white">
            <form action="index.php" method="POST">
                <input type="hidden" name="action" value="update_task">
                <input type="hidden" id="edit-task-id" name="task_id">
                <h3 class="text-lg leading-6 font-medium text-gray-900 border-b pb-3 mb-4">Edit Task QB</h3>
                <div class="space-y-4">
                    <div> <label class="block text-sm font-medium">QB User</label> <input type="text" id="edit-qb-user" name="qb_user" class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 sm:text-sm"> </div>
                    <div> <label class="block text-sm font-medium">QB Userdebug</label> <input type="text" id="edit-qb-userdebug" name="qb_userdebug" class="mt-1 block w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-indigo-500 sm:text-sm"> </div>
                </div>
                <div class="mt-6 flex justify-end space-x-3">
                    <button type="button" id="closeModal" class="px-4 py-2 bg-gray-200 text-gray-800 rounded-md hover:bg-gray-300">Batal</button>
                    <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
    
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.0.7/js/dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/2.0.7/js/dataTables.tailwindcss.min.js"></script>
    <script>
    $(document).ready(function() {
        const table = new DataTable('#tasksTable', {
            order: [[0, 'desc']], // Urutkan berdasarkan kolom pertama (ID implisit) secara menurun
            layout: { topStart: 'pageLength', topEnd: 'search', bottomStart: 'info', bottomEnd: 'paging' }
        });
        
        const toast = $('#toast'), toastMessage = $('#toast-message'), toastCloseBtn = $('#toast-close-btn');
        function showToast(message, isError = false) {
            if (message && message.trim() !== '') {
                toast.removeClass('bg-green-500 bg-red-500').addClass(isError ? 'bg-red-500' : 'bg-green-500');
                toastMessage.text(message);
                toast.removeClass('hidden');
            }
        }
        toastCloseBtn.on('click', function() { toast.addClass('hidden'); });
        
        <?php if (!empty($notification)): ?>showToast('<?= addslashes($notification) ?>');<?php endif; ?>

        // --- LOGIKA BARU: TAMBAH BARIS MANUAL ---
        $('#add-row-btn').on('click', function() {
            // Cek jika sudah ada baris baru, jangan tambah lagi
            if ($('#new-row').length > 0) {
                showToast('Selesaikan pengisian baris baru terlebih dahulu.', true);
                return;
            }

            const newRow = table.row.add([
                '<input type="text" name="model_name" class="new-row-input" placeholder="SM-XXXX">',
                '<input type="text" name="ap" class="new-row-input" placeholder="AP Version" required>',
                '<input type="text" name="cp" class="new-row-input" placeholder="CP Version">',
                '<input type="text" name="csc" class="new-row-input" placeholder="CSC Version">',
                '<input type="text" name="request_type" class="new-row-input" placeholder="Normal/SMR/SKU">',
                '<input type="text" name="qb_user" class="new-row-input" placeholder="QB User ID">',
                '<input type="text" name="qb_userdebug" class="new-row-input" placeholder="QB Userdebug ID">',
                `<div class="flex justify-center gap-2">
                    <button class="text-green-600 hover:text-green-800 p-1 save-new-row-btn" title="Simpan"><i class="fas fa-check fa-fw"></i></button>
                    <button class="text-red-600 hover:text-red-800 p-1 cancel-new-row-btn" title="Batal"><i class="fas fa-times fa-fw"></i></button>
                </div>`
            ]).draw(false).node();
            
            $(newRow).attr('id', 'new-row').find('input').first().focus();
        });

        // Event delegation untuk tombol Simpan & Batal di baris baru
        $('#tasksTable tbody').on('click', '.cancel-new-row-btn', function() {
            table.row($(this).closest('tr')).remove().draw(false);
        });

        $('#tasksTable tbody').on('click', '.save-new-row-btn', function() {
            const row = $(this).closest('tr');
            const data = {};
            let isValid = true;
            
            row.find('input.new-row-input').each(function() {
                data[$(this).attr('name')] = $(this).val();
                if ($(this).prop('required') && $(this).val().trim() === '') {
                    isValid = false;
                    $(this).css('border-color', 'red');
                }
            });

            if (!isValid) {
                showToast('Kolom AP Version wajib diisi.', true);
                return;
            }

            // Kirim data ke server via AJAX
            $.ajax({
                url: 'index.php',
                type: 'POST',
                data: {
                    action: 'add_manual',
                    ...data
                },
                dataType: 'json',
                success: function(response) {
                    if (response.status === 'success') {
                        showToast(response.message);
                        // Reload halaman untuk menampilkan data terbaru
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showToast(response.message, true);
                    }
                },
                error: function() {
                    showToast('Terjadi kesalahan saat menghubungi server.', true);
                }
            });
        });

        // Sisa Javascript tidak berubah
        function fallbackCopyTextToClipboard(text) { /* ... */ }
        $('#copyTableBtn').on('click', function() { /* ... */ });
        const modal = $('#editModal');
        $('#tasksTable tbody').on('click', '.edit-btn', function() {
            const row = $(this).closest('tr');
            $('#edit-task-id').val(row.data('id'));
            $('#edit-qb-user').val($(this).data('qu'));
            $('#edit-qb-userdebug').val($(this).data('qud'));
            modal.removeClass('hidden');
        });
        $('#closeModal').on('click', () => modal.addClass('hidden'));
        
        // --- Implementasi fungsi copy & modal yang lengkap ---
        function fallbackCopyTextToClipboard(text) {
            let textArea = document.createElement("textarea"); textArea.value = text;
            textArea.style.position = "fixed"; textArea.style.top = "-9999px"; textArea.style.left = "-9999px";
            document.body.appendChild(textArea); textArea.focus(); textArea.select();
            let successful = false; try { successful = document.execCommand('copy'); } catch (err) { console.error('Fallback: Gagal menyalin', err); }
            document.body.removeChild(textArea); return successful;
        }
        $('#copyTableBtn').on('click', function() {
            let content = ''; const headers = [];
            $('#tasksTable thead th').each(function() {
                const headerText = $(this).text().trim(); if (headerText.toLowerCase() !== 'aksi') headers.push(headerText);
            });
            content += headers.join('\t') + '\n';
            table.rows({ search: 'applied' }).data().each(function(rowData) {
                const cleanedRow = rowData.map(cell => $('<div>').html(cell).text().trim());
                const rowToCopy = cleanedRow.slice(0, headers.length); content += rowToCopy.join('\t') + '\n';
            });
            if (navigator.clipboard) {
                navigator.clipboard.writeText(content.trim()).then(() => { showToast('Seluruh tabel (' + table.rows({ search: 'applied' }).count() + ' baris) berhasil disalin!');
                }).catch(err => {
                    if (fallbackCopyTextToClipboard(content.trim())) { showToast('Berhasil disalin (mode cadangan).'); } else { showToast('Gagal menyalin. Coba salin manual.', true); }
                });
            } else {
                if (fallbackCopyTextToClipboard(content.trim())) { showToast('Berhasil disalin (mode cadangan).'); } else { showToast('Gagal menyalin. Coba salin manual.', true); }
            }
        });
    });
    </script>
</body>
</html>