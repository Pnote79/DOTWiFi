@echo off
chcp 65001 >nul
setlocal

cd /d "%~dp0"

set "GIT_USER=Pnote79"
set "GIT_EMAIL=pnotesastradmaja@gmail.com"
set "REMOTE_URL=https://github.com/Pnote79/DOTWiFi.git"

echo ============================================================
echo   SINKRONISASI LOKAL KE GITHUB (UPDATE & HAPUS FILE LAMA)
echo ============================================================
echo.

where git >nul 2>&1
if errorlevel 1 (
    echo [ERROR] Git belum terinstal atau belum masuk PATH Windows.
    pause
    exit /b 1
)

if not exist ".git" (
    echo [INFO] Menginisialisasi repository Git baru...
    git init
    if errorlevel 1 goto :fail
    git branch -M main
)

git config user.name "%GIT_USER%"
git config user.email "%GIT_EMAIL%"

git remote get-url origin >nul 2>&1
if errorlevel 1 (
    echo [INFO] Menambahkan remote origin...
    git remote add origin "%REMOTE_URL%"
    if errorlevel 1 goto :fail
) else (
    git remote set-url origin "%REMOTE_URL%"
)

echo [INFO] Memastikan coffee_check diabaikan di .gitignore...
if not exist ".gitignore" (
    type nul > ".gitignore"
)

findstr /x /c:"coffee_check" ".gitignore" >nul 2>&1
if errorlevel 1 (
    echo coffee_check>> ".gitignore"
    echo **/coffee_check>> ".gitignore"
    echo coffee_check.*>> ".gitignore"
    echo **/coffee_check.*>> ".gitignore"
)

REM Lepas pelacakan semua file bernama coffee_check* dari GitHub (file lokal tetap aman)
for /f "delims=" %%F in ('git ls-files "*coffee_check*" 2^>nul') do (
    echo [INFO] Menghapus %%F dari GitHub tanpa menghapus file lokal...
    git rm --cached --ignore-unmatch "%%F" >nul 2>&1
)

echo [INFO] Memeriksa pembaruan metadata remote...
git fetch origin main >nul 2>&1

echo [INFO] Menyinkronkan file baru, file diubah, dan penghapusan file lokal...
git add -A
if errorlevel 1 goto :fail

git diff --cached --quiet
if not errorlevel 1 (
    echo [INFO] Tidak ada perubahan baru untuk di-commit.
    goto :push_step
)

echo.
echo [DAFTAR PERUBAHAN YANG AKAN DI-UPLOAD]
git status -s
echo.

set "COMMIT_MSG="
set /p "COMMIT_MSG=Masukkan pesan commit (kosongkan untuk otomatis): "
if "%COMMIT_MSG%"=="" (
    set "COMMIT_MSG=Sync lokal %date% %time%"
)

echo [INFO] Melakukan commit...
git commit -m "%COMMIT_MSG%"
if errorlevel 1 goto :fail

:push_step
echo [INFO] Mengunggah ke GitHub (origin main)...
git push -u origin main
if errorlevel 1 goto :fail

echo.
echo [SUKSES] Repository GitHub sudah sesuai dengan folder lokal!
pause
exit /b 0

:fail
echo.
echo [GAGAL] Terjadi error pada proses Git. Periksa pesan error di atas.
echo Tips: Jika push ditolak karena riwayat commit berbeda, jalankan: git push -u origin main --force-with-lease
pause
exit /b 1