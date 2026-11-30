// SAJI Hardware POS launcher.
//
// Starts the bundled PHP built-in server for the app, waits until it answers,
// then opens the default browser. Also used by the installer/uninstaller with
// --stop to shut the server down.
//
// Compiled by packaging/build-installer.ps1 with the .NET Framework csc.exe:
//   csc /target:winexe /win32icon:..\build\saji-pos.ico
//       /out:..\build\saji-pos.exe SajiPosLauncher.cs

using System;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Windows.Forms;

namespace SajiPos
{
    internal static class Program
    {
        private const string AppTitle = "SAJI Hardware POS";
        private const int FirstPort = 8000;
        private const int LastPort = 8010;

        [STAThread]
        private static int Main(string[] args)
        {
            string appDir = AppDomain.CurrentDomain.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar);
            string dataDir = Path.Combine(appDir, "data");
            string pidFile = Path.Combine(dataDir, "server.pid");

            if (args.Length > 0 && string.Equals(args[0], "--stop", StringComparison.OrdinalIgnoreCase))
            {
                return StopServer(pidFile);
            }

            string phpExe = Path.Combine(appDir, Path.Combine("php", "php.exe"));
            if (!File.Exists(phpExe))
            {
                MessageBox.Show(
                    "The bundled PHP runtime was not found at:\n\n" + phpExe +
                    "\n\nReinstall " + AppTitle + ", or run run-pos.bat from a full copy of the app.",
                    AppTitle, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 2;
            }

            int runningPort = ReadRunningPort(pidFile);
            if (runningPort > 0)
            {
                OpenBrowser(runningPort);
                return 0;
            }

            try
            {
                Directory.CreateDirectory(dataDir);
                Directory.CreateDirectory(Path.Combine(dataDir, "backups"));
                Directory.CreateDirectory(Path.Combine(dataDir, "logs"));
                Directory.CreateDirectory(Path.Combine(appDir, "php-conf.d"));
            }
            catch (Exception ex)
            {
                MessageBox.Show(
                    "Could not create the data folder:\n\n" + dataDir + "\n\n" + ex.Message,
                    AppTitle, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 3;
            }

            int port = FindFreePort();
            if (port == 0)
            {
                MessageBox.Show(
                    "Ports " + FirstPort + "-" + LastPort + " are all in use.\n\n" +
                    "Close the program using them (often a second POS server window) and try again.",
                    AppTitle, MessageBoxButtons.OK, MessageBoxIcon.Warning);
                return 4;
            }

            var psi = new ProcessStartInfo();
            psi.FileName = phpExe;
            psi.Arguments = "-c \"" + Path.Combine(appDir, "php-runtime.ini") + "\"" +
                            " -S 127.0.0.1:" + port.ToString(CultureInfo.InvariantCulture) +
                            " \"" + Path.Combine(appDir, "router.php") + "\"";
            psi.WorkingDirectory = appDir;
            psi.UseShellExecute = false;
            psi.CreateNoWindow = true;
            // Isolate from any machine-wide PHP conf.d folder that could point
            // extension_dir at the wrong build and stop SQLite from loading.
            psi.EnvironmentVariables["PHP_INI_SCAN_DIR"] = Path.Combine(appDir, "php-conf.d");
            psi.EnvironmentVariables["SAJI_DATA_PATH"] = dataDir;

            Process server;
            try
            {
                server = Process.Start(psi);
            }
            catch (Exception ex)
            {
                MessageBox.Show(
                    "The POS server could not be started:\n\n" + ex.Message,
                    AppTitle, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 5;
            }

            if (server == null)
            {
                return 5;
            }

            WritePidFile(pidFile, server.Id, port);

            if (!WaitForServer(port, server, 25000))
            {
                try { server.Kill(); } catch { }
                TryDelete(pidFile);
                MessageBox.Show(
                    "The POS server did not answer on http://127.0.0.1:" + port + "/ within 25 seconds.\n\n" +
                    "Check data\\logs\\php-error.log for details, then try again.",
                    AppTitle, MessageBoxButtons.OK, MessageBoxIcon.Error);
                return 6;
            }

            OpenBrowser(port);
            return 0;
        }

        private static int ReadRunningPort(string pidFile)
        {
            int pid;
            int port;
            if (!TryReadPidFile(pidFile, out pid, out port))
            {
                return 0;
            }

            try
            {
                Process process = Process.GetProcessById(pid);
                if (process.HasExited)
                {
                    TryDelete(pidFile);
                    return 0;
                }
            }
            catch
            {
                TryDelete(pidFile);
                return 0;
            }

            if (IsResponding(port))
            {
                return port;
            }

            // The recorded process is alive but not serving (crashed or still
            // starting up after a reboot). Clear it so we start cleanly.
            KillQuietly(pid);
            TryDelete(pidFile);
            return 0;
        }

        private static int StopServer(string pidFile)
        {
            int pid;
            int port;
            if (!TryReadPidFile(pidFile, out pid, out port))
            {
                TryDelete(pidFile);
                return 0;
            }

            KillQuietly(pid);
            TryDelete(pidFile);
            return 0;
        }

        private static bool TryReadPidFile(string pidFile, out int pid, out int port)
        {
            pid = 0;
            port = 0;
            try
            {
                if (!File.Exists(pidFile))
                {
                    return false;
                }

                string[] parts = File.ReadAllText(pidFile).Trim().Split(' ');
                if (parts.Length < 2)
                {
                    return false;
                }

                return int.TryParse(parts[0], NumberStyles.Integer, CultureInfo.InvariantCulture, out pid)
                    && int.TryParse(parts[1], NumberStyles.Integer, CultureInfo.InvariantCulture, out port)
                    && pid > 0
                    && port > 0;
            }
            catch
            {
                return false;
            }
        }

        private static void WritePidFile(string pidFile, int pid, int port)
        {
            try
            {
                File.WriteAllText(
                    pidFile,
                    pid.ToString(CultureInfo.InvariantCulture) + " " + port.ToString(CultureInfo.InvariantCulture));
            }
            catch
            {
                // A missing pid file only means --stop cannot find the server.
            }
        }

        private static int FindFreePort()
        {
            for (int port = FirstPort; port <= LastPort; port++)
            {
                TcpListener listener = null;
                try
                {
                    listener = new TcpListener(IPAddress.Loopback, port);
                    listener.Start();
                    return port;
                }
                catch
                {
                    // Port taken, try the next one.
                }
                finally
                {
                    if (listener != null)
                    {
                        try { listener.Stop(); } catch { }
                    }
                }
            }

            return 0;
        }

        private static bool WaitForServer(int port, Process server, int timeoutMs)
        {
            Stopwatch clock = Stopwatch.StartNew();
            while (clock.ElapsedMilliseconds < timeoutMs)
            {
                try
                {
                    if (server.HasExited)
                    {
                        return false;
                    }
                }
                catch
                {
                    // HasExited can throw if the handle was already released.
                }

                if (IsResponding(port))
                {
                    return true;
                }

                System.Threading.Thread.Sleep(250);
            }

            return false;
        }

        private static bool IsResponding(int port)
        {
            try
            {
                using (var client = new TcpClient())
                {
                    IAsyncResult result = client.BeginConnect(IPAddress.Loopback, port, null, null);
                    if (!result.AsyncWaitHandle.WaitOne(800))
                    {
                        return false;
                    }

                    client.EndConnect(result);
                    return true;
                }
            }
            catch
            {
                return false;
            }
        }

        private static void OpenBrowser(int port)
        {
            try
            {
                Process.Start(new ProcessStartInfo("http://127.0.0.1:" + port.ToString(CultureInfo.InvariantCulture) + "/")
                {
                    UseShellExecute = true
                });
            }
            catch (Exception ex)
            {
                MessageBox.Show(
                    "Open your browser at http://127.0.0.1:" + port + "/\n\n" + ex.Message,
                    AppTitle, MessageBoxButtons.OK, MessageBoxIcon.Information);
            }
        }

        private static void KillQuietly(int pid)
        {
            try
            {
                using (Process process = Process.GetProcessById(pid))
                {
                    process.Kill();
                    process.WaitForExit(5000);
                }
            }
            catch
            {
                // Already gone.
            }
        }

        private static void TryDelete(string path)
        {
            try
            {
                if (File.Exists(path))
                {
                    File.Delete(path);
                }
            }
            catch
            {
                // Best effort.
            }
        }
    }
}
