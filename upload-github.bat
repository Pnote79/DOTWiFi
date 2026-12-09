@echo off
chcp 65001 >nul
setlocal

cd /d "%~dp0"

set "GIT_USER=Pnote79"
set "GIT_EMAIL=pnotesastradmaja@gmail.com"
set "REMOTE_URL=https://github.com/Pnote79/DOTWiFi.git"
set "IGNORE_FILE=coffee_check.php"

echo ==================================================
echo   UPLOAD KE GITHUB (AMAN - TANPA HAPUS FILE REMOTE)
echo ==================================================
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

echo [INFO] Memastikan %IGNORE_FILE% ada di .gitignore...
if not exist ".gitignore" (
    type nul > ".gitignore"
)
findstr /x /c:"%IGNORE_FILE%" ".gitignore" >nul 2>&1
if errorlevel 1 (
    echo %IGNORE_FILE%>> ".gitignore"
    echo **/coffee_check.php>> ".gitignore"
)

echo [INFO] Mengambil data terbaru dari origin/main...
git fetch origin main >nul 2>&1
if not errorlevel 1 (
    git pull origin main --allow-unrelated-histories --no-edit
    if errorlevel 1 (
        echo.
        echo [PERHATIAN] Terjadi merge conflict saat pull!
        echo Selesaikan konflik di editor, lalu jalankan git add . dan git commit.
        pause
        exit /b 1
    )
) else (
    echo [INFO] Branch main di remote belum ada atau masih kosong. Melanjutkan...
)

REM Lepas pelacakan coffee_check.php jika sudah terlanjur ter-upload ke Git (file lokal tetap ada)
git ls-files --error-unmatch "%IGNORE_FILE%" >nul 2>&1
if not errorlevel 1 (
    echo [INFO] Melepas %IGNORE_FILE% dari pelacakan GitHub tanpa menghapus file lokal...
    git rm --cached --ignore-unmatch "%IGNORE_FILE%" >nul 2>&1
)
for /f "delims=" %%F in ('git ls-files "*/%IGNORE_FILE%" 2^>nul') do (
    git rm --cached --ignore-unmatch "%%F" >nul 2>&1
)

echo [INFO] Menambahkan file baru dan file yang diubah...
git add .
if errorlevel 1 goto :fail

git diff --cached --quiet
if not errorlevel 1 (
    echo [INFO] Tidak ada perubahan file baru untuk di-commit.
    goto :push_step
)

set "COMMIT_MSG="
set /p "COMMIT_MSG=Masukkan pesan commit (kosongkan untuk otomatis): "
if "%COMMIT_MSG%"=="" (
    set "COMMIT_MSG=Update %date% %time%"
)

echo [INFO] Melakukan commit...
git commit -m "%COMMIT_MSG%"
if errorlevel 1 goto :fail

:push_step
echo [INFO] Mengunggah ke GitHub (origin main)...
git push -u origin main
if errorlevel 1 goto :fail

echo.
echo [SUKSES] Semua perubahan berhasil diunggah ke %REMOTE_URL%
pause
exit /b 0

:fail
echo.
echo [GAGAL] Terjadi error pada proses Git. Periksa pesan error di atas.
pause
exit /b 1