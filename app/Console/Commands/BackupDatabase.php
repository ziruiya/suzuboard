<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Google\Cloud\Storage\StorageClient;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class BackupDatabase extends Command
{
    protected $signature = 'backup:database {upload?}';
    protected $description = '备份数据库并上传到 Google Cloud Storage';

    public function handle()
    {
        $isUpload = $this->argument('upload');
        // 如果是上传到云端则判断是否存在必要配置
        if($isUpload){
            $requiredConfigs = ['cloud_storage.google_cloud.key_file', 'cloud_storage.google_cloud.storage_bucket'];
            if (config('database.default') === 'mysql') {
                $requiredConfigs[] = 'database.connections.mysql';
            }
            foreach ($requiredConfigs as $config) {
                if (blank(config($config))) {
                    $this->error("❌：缺少必要配置项: $config ， 取消备份");
                    return self::FAILURE;
                }
            }
        }

        // 数据库备份逻辑
        try{
            if (config('database.default') === 'mysql'){
                $databaseBackupPath = storage_path('backup/' .  now()->format('Y-m-d_H-i-s') . '_' . config('database.connections.mysql.database') . '_database_backup.sql');
                $this->reserveBackup($databaseBackupPath);
                $this->info("1️⃣：开始备份Mysql");
                \Spatie\DbDumper\Databases\MySql::create()
                    ->setHost(config('database.connections.mysql.host'))
                    ->setPort(config('database.connections.mysql.port'))
                    ->setDbName(config('database.connections.mysql.database'))
                    ->setUserName(config('database.connections.mysql.username'))
                    ->setPassword(config('database.connections.mysql.password'))
                    ->dumpToFile($databaseBackupPath);
                $this->info("2️⃣：Mysql备份完成");
            }elseif(config('database.default') === 'sqlite'){
                $databaseBackupPath = storage_path('backup/' .  now()->format('Y-m-d_H-i-s') . '_sqlite'  . '_database_backup.sql');
                $this->reserveBackup($databaseBackupPath);
                $this->info("1️⃣：开始备份Sqlite");
                \Spatie\DbDumper\Databases\Sqlite::create()
                    ->setDbName(config('database.connections.sqlite.database'))
                    ->dumpToFile($databaseBackupPath);
                $this->info("2️⃣：Sqlite备份完成");
            }else{
                $this->error('备份失败，你的数据库不是sqlite或者mysql');
                return self::FAILURE;
            }
            $this->info('3️⃣：开始压缩备份文件');
            // 使用 gzip 压缩备份文件。F-P-01-07: stream the compressor
            // output chunk by chunk into the .part file instead of
            // loading the whole compressed backup into memory via
            // getOutput() (memory grew linearly with backup size and
            // OOM-killed large-database backups).
            $compressedBackupPath = $databaseBackupPath . '.gz';
            $partial = $compressedBackupPath . '.part';
            $stream = fopen($partial, 'xb');
            if (!$stream) {
                throw new \RuntimeException('无法创建压缩临时文件');
            }
            $writeFailed = false;
            try {
                $gzipCommand = new Process(["gzip", "-c", $databaseBackupPath]);
                $gzipCommand->run(function ($type, $buffer) use ($stream, &$writeFailed) {
                    if ($type === Process::OUT && fwrite($stream, $buffer) !== strlen($buffer)) {
                        $writeFailed = true;
                    }
                });
                if (!$gzipCommand->isSuccessful()) {
                    throw new \RuntimeException('文件压缩失败：' . $gzipCommand->getErrorOutput());
                }
                // 完整写入后再发布，避免短写或同名覆盖产生虚假备份。
                if ($writeFailed || !fflush($stream)
                    || (function_exists('fsync') && !fsync($stream))
                    || fstat($stream)['size'] === 0) {
                    throw new \RuntimeException('压缩备份写入不完整');
                }
            } finally {
                fclose($stream);
            }
            (new Process(['gzip', '-t', $partial]))->mustRun();
            if (!link($partial, $compressedBackupPath)) {
                throw new \RuntimeException('无法发布压缩备份');
            }
            unlink($partial);
            $this->info('4️⃣：文件压缩成功');
            if (!$isUpload){
                $this->info("🎉：数据库成功备份到：$compressedBackupPath");
            }else{
                // 传到云盘
                $this->info("5️⃣：开始将备份上传到Google Cloud");
                // Google Cloud Storage 配置
                $storage = new StorageClient([
                    'keyFilePath' => config('cloud_storage.google_cloud.key_file'),
                ]);
                $bucket = $storage->bucket(config('cloud_storage.google_cloud.storage_bucket'));
                $objectName = 'backup/' . now()->format('Y-m-d_H-i-s') . '_database_backup.sql.gz';
                // 上传文件
                $uploadStream = fopen($compressedBackupPath, 'r');
                try {
                    $bucket->upload($uploadStream, [
                        'name' => $objectName,
                    ]);
                } finally {
                    if (is_resource($uploadStream)) {
                        fclose($uploadStream);
                    }
                }
        
                // 输出文件链接
                Log::channel('backup')->info("🎉：数据库备份已上传到 Google Cloud Storage: $objectName");
                $this->info("🎉：数据库备份已上传到 Google Cloud Storage: $objectName");
                File::delete($compressedBackupPath);
            }
            unlink($databaseBackupPath);
            return self::SUCCESS;
        }catch(\Throwable $e){
            // 转储/连接异常全文可能携带主机、用户等连接细节，只记异常类名。
            Log::channel('backup')->error('😔：数据库备份失败', ['exception_class' => $e::class]);
            $this->error('😔：数据库备份失败（' . $e::class . '）');
            return self::FAILURE;
        }
    }

    private function reserveBackup(string $path): void
    {
        if (file_exists($path . '.gz') || !($file = fopen($path, 'xb'))) {
            throw new \RuntimeException('无法独占创建备份文件：' . $path);
        }
        fclose($file);
    }
}
