// Dukani POS launcher.
//
// Starts the bundled PHP built-in server for the app, waits until it answers,
// opens the default browser, then stays alive as a supervisor. While the POS
// page is open it sends heartbeats; when the browser/app is closed the launcher
// stops the PHP server so the port is released. Also used by the installer and
// uninstaller with --stop to shut the server down.
//
// Compiled by packaging/build-installer.ps1 with the .NET Framework csc.exe:
//   csc /target:winexe /win32icon:..\build\dukani-pos.ico
//       /out:..\build\dukani-pos.exe DukaniPosLauncher.cs

using System;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Windows.Forms;

namespace DukaniPos
{
    internal static class Program
    {
        private const string AppTitle = "Dukani POS";
        private const int FirstPort = 8000;
        private const int LastPort = 8010;

        // The page sends a heartbeat every 2 seconds. Give a reload or a second
        // open tab enough time to prove the app is still open after a goodbye.
        private const double GoodbyeGraceSeconds = 15.0;

        private static IntPtr jobHandle = IntPtr.Zero;

        [STAThread]
        private static int Main(string[] args)
        {
            string appDir = AppDomain.CurrentDomain.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar);
            string dataDir = Path.Combine(appDir, "data");
            string logsDir = Path.Combine(dataDir, "logs");
            string pidFile = Path.Combine(dataDir, "server.pid");
            string heartbeatFile = Path.Combine(logsDir, "runtime.heartbeat");
            string goodbyeFile = Path.Combine(logsDir, "runtime.goodbye");
            string superviseFlag = Path.Combine(logsDir, "runtime.supervise");

            if (args.Length > 0 && string.Equals(args[0], "--stop", StringComparison.OrdinalIgnoreCase))
            {
                return StopServer(pidFile, heartbeatFile, goodbyeFile, superviseFlag);
            }

            // Internal mode: adopt an already-running server (for example after
            // the supervisor was killed, or a second launch found the old
            // server) and supervise it until the browser closes.
            if (args.Length >= 3 && string.Equals(args[0], "--supervise-server", StringComparison.OrdinalIgnoreCase))
            {
                int existingPid;
                int existingPort;
                if (!int.TryParse(args[1], NumberStyles.Integer, CultureInfo.InvariantCulture, out existingPid)
                    || !int.TryParse(args[2], NumberStyles.Integer, CultureInfo.InvariantCulture, out existingPort)
                    || existingPid <= 0
                    || existingPort <= 0)
                {
                    return 0;
                }

                Process existing;
                try
                {
                    existing = Process.GetProcessById(existingPid);
                    if (existing.HasExited)
                    {
                        return 0;
                    }
                }
                catch
                {
                    return 0;
                }

                WritePidFile(pidFile, existingPid, existingPort, Process.GetCurrentProcess().Id);
                AttachProcessToJob(existing);
                WriteFlag(superviseFlag);
                WriteTimestamp(heartbeatFile, UnixNow());
                TryDelete(goodbyeFile);
                return Supervise(pidFile, heartbeatFile, goodbyeFile, superviseFlag, existing);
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

            int runningServerPid;
            int runningPort;
            int runningSupervisorPid;
            if (FindRunningServer(pidFile, out runningServerPid, out runningPort, out runningSupervisorPid))
            {
                EnsureSupervisor(appDir, pidFile, runningServerPid, runningPort, runningSupervisorPid);
                // A quick relaunch just after closing the tab should keep the
                // server alive for the new page instead of finishing the old
                // shutdown grace period.
                WriteTimestamp(heartbeatFile, UnixNow());
                TryDelete(goodbyeFile);
                OpenBrowser(runningPort);
                return 0;
            }

            try
            {
                Directory.CreateDirectory(dataDir);
                Directory.CreateDirectory(Path.Combine(dataDir, "backups"));
                Directory.CreateDirectory(logsDir);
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
            psi.EnvironmentVariables["DUKANI_DATA_PATH"] = dataDir;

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

            int currentPid = Process.GetCurrentProcess().Id;
            WritePidFile(pidFile, server.Id, port, currentPid);
            AttachProcessToJob(server);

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

            WriteFlag(superviseFlag);
            WriteTimestamp(heartbeatFile, UnixNow());
            TryDelete(goodbyeFile);
            OpenBrowser(port);
            return Supervise(pidFile, heartbeatFile, goodbyeFile, superviseFlag, server);
        }

        private static bool FindRunningServer(string pidFile, out int pid, out int port, out int supervisorPid)
        {
            pid = 0;
            port = 0;
            supervisorPid = 0;
            if (!TryReadPidFile(pidFile, out pid, out port, out supervisorPid))
            {
                pid = 0;
                port = 0;
                supervisorPid = 0;
                return false;
            }

            try
            {
                Process process = Process.GetProcessById(pid);
                if (process.HasExited)
                {
                    KillQuietly(supervisorPid);
                    TryDelete(pidFile);
                    pid = 0;
                    port = 0;
                    supervisorPid = 0;
                    return false;
                }
            }
            catch
            {
                KillQuietly(supervisorPid);
                TryDelete(pidFile);
                pid = 0;
                port = 0;
                supervisorPid = 0;
                return false;
            }

            if (IsResponding(port))
            {
                return true;
            }

            // The recorded process is alive but not serving (crashed or still
            // starting up after a reboot). Clear it so we start cleanly.
            KillQuietly(pid);
            KillQuietly(supervisorPid);
            TryDelete(pidFile);
            pid = 0;
            port = 0;
            supervisorPid = 0;
            return false;
        }

        private static void EnsureSupervisor(string appDir, string pidFile, int serverPid, int port, int supervisorPid)
        {
            if (supervisorPid > 0 && IsProcessAlive(supervisorPid))
            {
                return;
            }

            try
            {
                var psi = new ProcessStartInfo();
                psi.FileName = Application.ExecutablePath;
                psi.Arguments = "--supervise-server " +
                                serverPid.ToString(CultureInfo.InvariantCulture) + " " +
                                port.ToString(CultureInfo.InvariantCulture);
                psi.WorkingDirectory = appDir;
                psi.UseShellExecute = false;
                psi.CreateNoWindow = true;
                Process.Start(psi);
            }
            catch
            {
                // Supervision is best effort; the server still works.
            }
        }

        private static int Supervise(string pidFile, string heartbeatFile, string goodbyeFile, string superviseFlag, Process server)
        {
            DateTime lastTick = DateTime.UtcNow;
            try
            {
                while (true)
                {
                    if (server.HasExited)
                    {
                        break;
                    }

                    DateTime nowUtc = DateTime.UtcNow;
                    double now = UnixNow();

                    // If the PC slept/resumed, do not mistake the pause for a
                    // closed browser; refresh the heartbeat once.
                    if ((nowUtc - lastTick).TotalSeconds > 30.0)
                    {
                        WriteTimestamp(heartbeatFile, now);
                    }
                    lastTick = nowUtc;

                    double heartbeat = ReadTimestamp(heartbeatFile);
                    double goodbye = ReadTimestamp(goodbyeFile);

                    if (goodbye > 0)
                    {
                        if (heartbeat > goodbye)
                        {
                            // A reload or another open tab is still alive:
                            // cancel the shutdown request and return to normal
                            // supervision instead of staying in a short grace
                            // period for the rest of the session.
                            TryDelete(goodbyeFile);
                            goodbye = 0;
                        }
                        else if (now - goodbye >= GoodbyeGraceSeconds)
                        {
                            KillQuietly(server.Id);
                            break;
                        }
                    }
                    // Do not stop the server for a missed heartbeat alone:
                    // background tabs can be throttled/frozen and long PHP
                    // requests can delay heartbeats, which would otherwise kill
                    // an operation mid-flight. Closing the page still sends a
                    // goodbye, and --stop remains the explicit shutdown path.

                    System.Threading.Thread.Sleep(250);
                }
            }
            finally
            {
                try
                {
                    if (!server.HasExited)
                    {
                        server.Kill();
                        server.WaitForExit(5000);
                    }
                }
                catch
                {
                    // Already stopped.
                }

                TryDelete(pidFile);
                TryDelete(heartbeatFile);
                TryDelete(goodbyeFile);
                TryDelete(superviseFlag);
            }

            return 0;
        }

        private static int StopServer(string pidFile, string heartbeatFile, string goodbyeFile, string superviseFlag)
        {
            int pid;
            int port;
            int supervisorPid;
            if (!TryReadPidFile(pidFile, out pid, out port, out supervisorPid))
            {
                TryDelete(pidFile);
                TryDelete(heartbeatFile);
                TryDelete(goodbyeFile);
                TryDelete(superviseFlag);
                return 0;
            }

            KillQuietly(pid);
            if (supervisorPid > 0 && supervisorPid != Process.GetCurrentProcess().Id)
            {
                KillQuietly(supervisorPid);
            }
            TryDelete(pidFile);
            TryDelete(heartbeatFile);
            TryDelete(goodbyeFile);
            TryDelete(superviseFlag);
            return 0;
        }

        private static bool TryReadPidFile(string pidFile, out int pid, out int port, out int supervisorPid)
        {
            pid = 0;
            port = 0;
            supervisorPid = 0;
            try
            {
                if (!File.Exists(pidFile))
                {
                    return false;
                }

                string[] parts = File.ReadAllText(pidFile).Trim().Split(new[] { ' ' }, StringSplitOptions.RemoveEmptyEntries);
                if (parts.Length < 2)
                {
                    return false;
                }

                int parsedSupervisor = 0;
                if (parts.Length >= 3)
                {
                    int.TryParse(parts[2], NumberStyles.Integer, CultureInfo.InvariantCulture, out parsedSupervisor);
                }

                return int.TryParse(parts[0], NumberStyles.Integer, CultureInfo.InvariantCulture, out pid)
                    && int.TryParse(parts[1], NumberStyles.Integer, CultureInfo.InvariantCulture, out port)
                    && pid > 0
                    && port > 0
                    && (supervisorPid = parsedSupervisor) >= 0;
            }
            catch
            {
                return false;
            }
        }

        private static void WritePidFile(string pidFile, int pid, int port, int supervisorPid)
        {
            try
            {
                File.WriteAllText(
                    pidFile,
                    pid.ToString(CultureInfo.InvariantCulture) + " " +
                    port.ToString(CultureInfo.InvariantCulture) + " " +
                    supervisorPid.ToString(CultureInfo.InvariantCulture));
            }
            catch
            {
                // A missing pid file only means --stop cannot find the server.
            }
        }

        private static double UnixNow()
        {
            return (DateTime.UtcNow - new DateTime(1970, 1, 1, 0, 0, 0, DateTimeKind.Utc)).TotalSeconds;
        }

        private static double ReadTimestamp(string path)
        {
            try
            {
                if (!File.Exists(path))
                {
                    return 0;
                }

                double value;
                if (double.TryParse(File.ReadAllText(path).Trim(), NumberStyles.Float, CultureInfo.InvariantCulture, out value))
                {
                    return value;
                }
            }
            catch
            {
                // Treat unreadable signal files as missing.
            }
            return 0;
        }

        private static void WriteTimestamp(string path, double value)
        {
            try
            {
                string directory = Path.GetDirectoryName(path);
                if (!string.IsNullOrEmpty(directory))
                {
                    Directory.CreateDirectory(directory);
                }
                File.WriteAllText(path, value.ToString("0.000000", CultureInfo.InvariantCulture));
            }
            catch
            {
                // Best effort; the supervisor falls back to stale detection.
            }
        }

        private static void WriteFlag(string path)
        {
            try
            {
                string directory = Path.GetDirectoryName(path);
                if (!string.IsNullOrEmpty(directory))
                {
                    Directory.CreateDirectory(directory);
                }
                File.WriteAllText(path, "1");
            }
            catch
            {
                // Best effort; the server still stops via the stale timeout.
            }
        }

        private static bool IsProcessAlive(int pid)
        {
            if (pid <= 0)
            {
                return false;
            }

            try
            {
                Process process = Process.GetProcessById(pid);
                return !process.HasExited;
            }
            catch
            {
                return false;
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

        private static void AttachProcessToJob(Process process)
        {
            try
            {
                if (jobHandle == IntPtr.Zero)
                {
                    IntPtr job = CreateJobObject(IntPtr.Zero, null);
                    if (job == IntPtr.Zero)
                    {
                        return;
                    }

                    var info = new JOBOBJECT_EXTENDED_LIMIT_INFORMATION();
                    info.BasicLimitInformation.LimitFlags = JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE;
                    uint length = (uint)Marshal.SizeOf(typeof(JOBOBJECT_EXTENDED_LIMIT_INFORMATION));
                    if (!SetInformationJobObject(job, JobObjectExtendedLimitInformation, ref info, length))
                    {
                        CloseHandle(job);
                        return;
                    }
                    jobHandle = job;
                }

                AssignProcessToJobObject(jobHandle, process.Handle);
            }
            catch
            {
                // If the OS refuses, the heartbeat supervisor still stops the
                // server; the job object is an extra guarantee.
            }
        }

        private static void KillQuietly(int pid)
        {
            if (pid <= 0)
            {
                return;
            }
            try
            {
                using (Process process = Process.GetProcessById(pid))
                {
                    if (process.HasExited)
                    {
                        return;
                    }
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

        private const int JobObjectExtendedLimitInformation = 9;
        private const uint JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE = 0x2000;

        [StructLayout(LayoutKind.Sequential)]
        private struct JOBOBJECT_BASIC_LIMIT_INFORMATION
        {
            public long PerProcessUserTimeLimit;
            public long PerJobUserTimeLimit;
            public uint LimitFlags;
            public UIntPtr MinimumWorkingSetSize;
            public UIntPtr MaximumWorkingSetSize;
            public uint ActiveProcessLimit;
            public UIntPtr Affinity;
            public uint PriorityClass;
            public uint SchedulingClass;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct IO_COUNTERS
        {
            public ulong ReadOperationCount;
            public ulong WriteOperationCount;
            public ulong OtherOperationCount;
            public ulong ReadTransferCount;
            public ulong WriteTransferCount;
            public ulong OtherTransferCount;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct JOBOBJECT_EXTENDED_LIMIT_INFORMATION
        {
            public JOBOBJECT_BASIC_LIMIT_INFORMATION BasicLimitInformation;
            public IO_COUNTERS IoInfo;
            public UIntPtr ProcessMemoryLimit;
            public UIntPtr JobMemoryLimit;
            public UIntPtr PeakProcessMemoryUsed;
            public UIntPtr PeakJobMemoryUsed;
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern IntPtr CreateJobObject(IntPtr lpJobAttributes, string lpName);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetInformationJobObject(
            IntPtr hJob,
            int infoClass,
            ref JOBOBJECT_EXTENDED_LIMIT_INFORMATION lpJobObjectInfo,
            uint cbJobObjectInfoLength);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool AssignProcessToJobObject(IntPtr hJob, IntPtr hProcess);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool CloseHandle(IntPtr hObject);
    }
}
